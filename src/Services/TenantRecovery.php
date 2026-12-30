<?php

declare(strict_types=1);

namespace NexusScholar\LaravelTenantSqlite\Services;

use Illuminate\Filesystem\Filesystem;
use NexusScholar\LaravelTenantSqlite\Exceptions\TenantRecoveryFailed;
use NexusScholar\LaravelTenantSqlite\Models\TenantDatabaseRecord;
use NexusScholar\LaravelTenantSqlite\Support\RecoveryResult;
use NexusScholar\LaravelTenantSqlite\Support\TenantContext;
use Throwable;

final class TenantRecovery
{
    public function __construct(private TenantArtifacts $artifacts, private Filesystem $files) {}

    public function apply(TenantContext $tenant, ?string $source, bool $import): RecoveryResult
    {
        $path = $tenant->databasePath;
        $dir = dirname($path);
        $this->files->ensureDirectoryExists($dir);
        $lock = fopen($path.'.recovery.lock', 'c');
        if (! $lock || ! flock($lock, LOCK_EX | LOCK_NB)) {
            throw new TenantRecoveryFailed('Cannot obtain recovery lock.');
        }
        $stage = $path.'.'.bin2hex(random_bytes(12)).'.part';
        try {
            $record = TenantDatabaseRecord::query()->where('tenant_key', $tenant->tenantKey)->first();
            if ($import) {
                if ($record || file_exists($path) || TenantDatabaseRecord::query()->where('tenant_type', $tenant->ownerType)->where('tenant_id', (string) $tenant->ownerId)->exists()) {
                    throw new TenantRecoveryFailed('Import requires a new tenant and an unused destination.');
                }
                $record = new TenantDatabaseRecord([
                    'tenant_key' => $tenant->tenantKey, 'tenant_type' => $tenant->ownerType,
                    'tenant_id' => (string) $tenant->ownerId, 'driver' => 'sqlite', 'database_path' => $path,
                ]);
            } elseif (! $record || ! in_array($record->status, ['active', 'archived'], true) || $record->database_path !== $path) {
                throw new TenantRecoveryFailed('Restore requires an active or archived registration at its original path.');
            }
            $archive = $record->status === 'archived' ? ($record->meta['archived_path'] ?? null) : null;
            $source ??= $archive;
            if (! $source || ! is_file($source) || (is_file($path) && realpath($source) === realpath($path))) {
                throw new TenantRecoveryFailed('Supply a separate backup file or an archived tenant.');
            }
            if (file_exists($path) && (! is_file($path) || $record->status === 'archived')) {
                throw new TenantRecoveryFailed('Unexpected file at recovery destination.');
            }
            $this->artifacts->requireOffline($path);
            $verified = $this->artifacts->stage($source, $stage);
            if ($import && $verified->tenantKey === null) {
                throw new TenantRecoveryFailed('Import requires a versioned tenant export.');
            }
            if (! $import) {
                $backupDir = config('tenant-database.backup.directory').DIRECTORY_SEPARATOR.$tenant->tenantKey;
                $previous = $record->meta['recovery']['previous_path'] ?? null;
                $matches = $verified->tenantKey !== null
                    ? $verified->tenantKey === $tenant->tenantKey
                    : (($archive && realpath($archive) === realpath($source)) || ($previous && realpath($previous) === realpath($source)) || dirname((string) realpath($source)) === realpath($backupDir));
                if (! $matches) {
                    throw new TenantRecoveryFailed('Snapshot does not match this tenant. Use its registered archive, local backup directory or matching export.');
                }
            }
            $this->artifacts->requireOffline($stage);

            return $this->publish($record, $stage, new RecoveryResult($tenant, $verified, is_file($path) ? $path.'.'.bin2hex(random_bytes(8)).'.previous' : null));
        } finally {
            try {
                $this->artifacts->cleanup($stage);
            } finally {
                fclose($lock);
            }
        }
    }

    private function publish(TenantDatabaseRecord $record, string $stage, RecoveryResult $result): RecoveryResult
    {
        $path = $result->tenant->databasePath;
        $previous = $result->previousPath;
        $connection = $record->getConnection();
        if ($connection->transactionLevel() !== 0) {
            throw new TenantRecoveryFailed('Finish the central transaction before recovery.');
        }
        $moved = false;
        $installed = false;
        try {
            $connection->transaction(function () use ($record, $stage, $result, $path, $previous, &$moved, &$installed) {
                $this->artifacts->requireOffline($path);
                if ($previous !== null) {
                    if (! $this->files->move($path, $previous)) {
                        throw new TenantRecoveryFailed('Failed to preserve the previous database.');
                    }
                    $moved = true;
                }
                if (file_exists($path) || ! $this->files->move($stage, $path)) {
                    throw new TenantRecoveryFailed('Failed to install the staged database.');
                }
                $installed = true;
                $meta = $record->meta ?? [];
                if (isset($meta['archived_path'])) {
                    $meta['previous_archive'] = $meta['archived_path'];
                    unset($meta['archived_path']);
                }
                $meta['recovery'] = ['sha256' => $result->source->sha256, 'source_key' => $result->source->tenantKey,
                    'previous_path' => $previous, 'at' => now()->toIso8601String()];
                if (! $record->forceFill(['status' => 'active', 'archived_at' => null, 'size_bytes' => $result->source->bytes,
                    'last_migrated_at' => null, 'schema_version' => null, 'meta' => $meta])->save()) {
                    throw new TenantRecoveryFailed('Registration update was rejected.');
                }
            });
        } catch (Throwable $e) {
            if (($installed && ! $this->files->move($path, $stage)) || ($moved && ! $this->files->move($previous, $path))) {
                throw new TenantRecoveryFailed("Manual reconciliation required at {$path}. Previous file: {$previous}", previous: $e);
            }
            throw $e;
        }

        return $result;
    }
}
