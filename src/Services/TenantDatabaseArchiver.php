<?php

declare(strict_types=1);

namespace NexusScholar\LaravelTenantSqlite\Services;

use Illuminate\Filesystem\Filesystem;
use NexusScholar\LaravelTenantSqlite\Contracts\ArchivesTenantDatabase;
use NexusScholar\LaravelTenantSqlite\Events\TenantDatabaseArchived;
use NexusScholar\LaravelTenantSqlite\Exceptions\TenantArchiveFailed;
use NexusScholar\LaravelTenantSqlite\Models\TenantDatabaseRecord;
use NexusScholar\LaravelTenantSqlite\Support\ArchiveResult;
use NexusScholar\LaravelTenantSqlite\Support\TenantContext;
use Throwable;

class TenantDatabaseArchiver implements ArchivesTenantDatabase
{
    public function __construct(private readonly Filesystem $filesystem) {}

    public function archive(TenantContext $context): ArchiveResult
    {
        $source = $context->databasePath;
        if (! $this->filesystem->isFile($source)) {
            throw new TenantArchiveFailed('Cannot archive a missing tenant database.');
        }

        $record = TenantDatabaseRecord::query()->where('tenant_key', $context->tenantKey)->first();
        if ($record !== null && ($record->database_path !== $source || $record->status !== 'active')) {
            throw new TenantArchiveFailed('Tenant database is inactive or differs from its registered path.');
        }

        // Moving only the main file can strand committed WAL pages or a rollback journal.
        foreach (['-wal', '-shm', '-journal'] as $suffix) {
            if ($this->filesystem->exists($source.$suffix)) {
                throw new TenantArchiveFailed('Close all tenant connections and resolve SQLite sidecar files before archiving.');
            }
        }

        try {
            $path = $this->archivePath($context->tenantKey);
            $this->filesystem->ensureDirectoryExists(dirname($path));
            if ($this->filesystem->exists($path)) {
                throw new TenantArchiveFailed('Refusing to overwrite an existing tenant archive.');
            }

            if (! $this->filesystem->move($source, $path)
                || ! $this->filesystem->isFile($path)
                || $this->filesystem->exists($source)) {
                throw new TenantArchiveFailed('Failed to move tenant database to the archive.');
            }

            if ($record !== null) {
                $meta = array_merge($record->meta ?? [], [
                    'archived_path' => $path,
                ]);

                if (! $record->forceFill([
                    'status' => 'archived',
                    'archived_at' => now(),
                    'meta' => $meta,
                ])->save()) {
                    throw new TenantArchiveFailed("File moved to {$path} but archive metadata was not saved.");
                }
            }

            $result = new ArchiveResult($context, $path, true);

            event(new TenantDatabaseArchived($result));

            return $result;
        } catch (TenantArchiveFailed $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new TenantArchiveFailed('Failed to archive tenant database.', previous: $e);
        }
    }

    private function archivePath(string $tenantKey): string
    {
        $root = (string) config('tenant-database.archive.directory', storage_path('app/tenant-archives'));
        $timestamp = now()->format('Ymd_His_u');

        return rtrim($root, DIRECTORY_SEPARATOR)
            .DIRECTORY_SEPARATOR
            .$tenantKey
            .DIRECTORY_SEPARATOR
            .$timestamp
            .'-tenant.sqlite';
    }
}
