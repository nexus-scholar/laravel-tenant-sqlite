<?php

declare(strict_types=1);

namespace NexusScholar\LaravelTenantSqlite\Services;

use Illuminate\Filesystem\Filesystem;
use NexusScholar\LaravelTenantSqlite\Contracts\PurgesTenantDatabase;
use NexusScholar\LaravelTenantSqlite\Events\TenantDatabasePurged;
use NexusScholar\LaravelTenantSqlite\Exceptions\TenantPurgeFailed;
use NexusScholar\LaravelTenantSqlite\Models\TenantDatabaseRecord;
use NexusScholar\LaravelTenantSqlite\Support\PurgeResult;
use NexusScholar\LaravelTenantSqlite\Support\TenantContext;
use Throwable;

class TenantDatabasePurger implements PurgesTenantDatabase
{
    public function __construct(private readonly Filesystem $filesystem) {}

    public function purge(TenantContext $context, bool $force = false): PurgeResult
    {
        if (! $force) {
            throw new TenantPurgeFailed('Purge requires the --force flag.');
        }

        $record = TenantDatabaseRecord::query()->where('tenant_key', $context->tenantKey)->first();
        $path = $context->databasePath;
        if ($record?->status === 'archived') {
            $path = (string) ($record->meta['archived_path'] ?? '');
        } elseif ($record !== null && $this->filesystem->isFile($path)
            && ($record->status !== 'active' || $record->database_path !== $path)) {
            throw new TenantPurgeFailed('Tenant database is inactive or differs from its registered path.');
        }

        if (! $this->filesystem->isFile($path)) {
            throw new TenantPurgeFailed('Cannot purge a missing tenant database file.');
        }

        foreach (['-wal', '-shm', '-journal'] as $suffix) {
            if ($this->filesystem->exists($path.$suffix)) {
                throw new TenantPurgeFailed('Close all tenant connections and resolve SQLite sidecar files before purging.');
            }
        }

        try {
            if (! $this->filesystem->delete($path) || $this->filesystem->exists($path)) {
                throw new TenantPurgeFailed('Failed to delete tenant database file.');
            }

            if ($record !== null) {
                $meta = array_merge($record->meta ?? [], [
                    'purged_path' => $path,
                ]);

                if (! $record->forceFill([
                    'status' => 'purged',
                    'purged_at' => now(),
                    'meta' => $meta,
                ])->save()) {
                    throw new TenantPurgeFailed('File deleted but purge metadata was not saved.');
                }
            }

            $result = new PurgeResult($context, $path, true);

            event(new TenantDatabasePurged($result));

            return $result;
        } catch (TenantPurgeFailed $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new TenantPurgeFailed('Failed to purge tenant database.', previous: $e);
        }
    }
}
