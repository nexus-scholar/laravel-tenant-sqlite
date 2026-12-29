<?php

declare(strict_types=1);

namespace NexusScholar\LaravelTenantSqlite\Services;

use Illuminate\Filesystem\Filesystem;
use NexusScholar\LaravelTenantSqlite\Contracts\BacksUpTenantDatabase;
use NexusScholar\LaravelTenantSqlite\Exceptions\TenantBackupFailed;
use NexusScholar\LaravelTenantSqlite\Models\TenantDatabaseRecord;
use NexusScholar\LaravelTenantSqlite\Support\BackupResult;
use NexusScholar\LaravelTenantSqlite\Support\TenantContext;
use PDO;
use Throwable;
use ZipArchive;

class TenantDatabaseBackupManager implements BacksUpTenantDatabase
{
    public function __construct(private readonly Filesystem $filesystem)
    {
    }

    public function backup(TenantContext $context, ?string $name = null, bool $compress = false): BackupResult
    {
        $source = $context->databasePath;
        if (! $this->filesystem->isFile($source)) {
            throw new TenantBackupFailed('Cannot back up a missing tenant database.');
        }

        $record = TenantDatabaseRecord::query()->where('tenant_key', $context->tenantKey)->first();
        if ($record !== null && ($record->database_path !== $source || $record->status !== 'active')) {
            throw new TenantBackupFailed('Tenant database is inactive or differs from its registered path.');
        }

        $directory = $this->backupDirectory($context->tenantKey);
        $label = trim((string) $name);
        if (preg_match('~[\\\\/\x00-\x1f]~', $label)) {
            throw new TenantBackupFailed('Backup name must be a file label.');
        }

        $prefix = $directory . DIRECTORY_SEPARATOR . now()->format('Ymd_His')
            . '-' . bin2hex(random_bytes(8)) . '-' . ($label === '' ? 'tenant' : $label);
        $path = $prefix . ($compress ? '.zip' : '.sqlite');
        $snapshot = $prefix . '.sqlite.part';
        $archive = $prefix . '.zip.part';

        try {
            $this->filesystem->ensureDirectoryExists($directory);
            $this->snapshot($source, $snapshot);
            if ($compress) {
                $this->zipBackup($snapshot, $archive, basename($source));
                if (! $this->filesystem->delete($snapshot)) {
                    throw new TenantBackupFailed('Failed to remove temporary uncompressed snapshot.');
                }
            }

            if (! $this->filesystem->move($compress ? $archive : $snapshot, $path)) {
                throw new TenantBackupFailed('Failed to publish the backup.');
            }
        } catch (TenantBackupFailed $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new TenantBackupFailed('Failed to create tenant snapshot.', previous: $e);
        } finally {
            foreach ([$snapshot, $archive] as $temporary) {
                if (is_file($temporary) && ! $this->filesystem->delete($temporary)) {
                    throw new TenantBackupFailed("Failed to remove temporary backup file {$temporary}.");
                }
            }
        }

        if ($record !== null) {
            $meta = array_merge($record->meta ?? [], [
                'last_backup_at' => now()->toIso8601String(),
                'last_backup_path' => $path,
            ]);

            if (! $record->forceFill(['meta' => $meta])->save()) {
                throw new TenantBackupFailed("Snapshot published at {$path} but metadata was not saved.");
            }
        }

        $result = new BackupResult($context, $path);

        event(new \NexusScholar\LaravelTenantSqlite\Events\TenantDatabaseBackedUp($result));

        return $result;
    }

    private function backupDirectory(string $tenantKey): string
    {
        $root = (string) config('tenant-database.backup.directory', storage_path('app/tenant-backups'));

        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $tenantKey;
    }

    private function snapshot(string $source, string $target): void
    {
        // Keep the caller's transaction untouched and never create a missing source.
        $flags = PHP_VERSION_ID >= 80400
            ? [\Pdo\Sqlite::ATTR_OPEN_FLAGS => \Pdo\Sqlite::OPEN_READWRITE]
            : [PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READWRITE];
        $db = new PDO('sqlite:' . $source, options: $flags);
        $db->prepare('VACUUM INTO ?')->execute([$target]);
        $copy = new PDO('sqlite:' . $target, options: $flags);
        if ($copy->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN) !== ['ok']) {
            throw new TenantBackupFailed('SQLite snapshot failed integrity verification.');
        }
    }

    private function zipBackup(string $source, string $target, string $entry): void
    {
        if (! class_exists(ZipArchive::class)) {
            throw new TenantBackupFailed('ZIP compression is not available on this system.');
        }

        $zip = new ZipArchive();
        if ($zip->open($target, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new TenantBackupFailed('Failed to create backup archive.');
        }

        try {
            if (! $zip->addFile($source, $entry)) {
                throw new TenantBackupFailed('Failed to add snapshot to archive.');
            }
        } finally {
            if (! $zip->close()) {
                throw new TenantBackupFailed('Failed to finalize backup archive.');
            }
        }
    }
}
