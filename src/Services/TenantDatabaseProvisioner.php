<?php

declare(strict_types=1);

namespace NexusScholar\LaravelTenantSqlite\Services;

use Illuminate\Filesystem\Filesystem;
use NexusScholar\LaravelTenantSqlite\Contracts\ProvisionsTenantDatabase;
use NexusScholar\LaravelTenantSqlite\Events\TenantDatabaseCreated;
use NexusScholar\LaravelTenantSqlite\Exceptions\TenantProvisioningFailed;
use NexusScholar\LaravelTenantSqlite\Models\TenantDatabaseRecord;
use NexusScholar\LaravelTenantSqlite\Support\ProvisionResult;
use NexusScholar\LaravelTenantSqlite\Support\TenantContext;
use PDO;
use Throwable;

class TenantDatabaseProvisioner implements ProvisionsTenantDatabase
{
    public function __construct(private readonly Filesystem $filesystem) {}

    public function provision(TenantContext $context): ProvisionResult
    {
        $path = $context->databasePath;
        $dir = dirname($path);
        $created = false;

        $record = TenantDatabaseRecord::query()->where('tenant_key', $context->tenantKey)->first();
        if ($record !== null) {
            if ($record->status !== 'active' || $record->database_path !== $path || ! is_file($path)) {
                throw new TenantProvisioningFailed('Registered tenant database is inactive, relocated or missing. Explicit recovery is required.');
            }

            return new ProvisionResult($context, $path, created: false, bootstrapped: false, schemaVersion: null);
        }

        try {
            if (! $this->filesystem->exists($dir)) {
                if (! $this->filesystem->makeDirectory($dir, 0755, true) && ! is_dir($dir)) {
                    throw new TenantProvisioningFailed('Failed to create tenant database directory.');
                }
            }

            if (! $this->filesystem->exists($path)) {
                // Exclusive creation avoids truncating a file opened by a competing provisioner.
                $file = fopen($path, 'xb');
                if ($file === false || ! fclose($file)) {
                    throw new TenantProvisioningFailed('Failed to create tenant database file.');
                }
                $created = true;
            }

            $this->applyPragmas($path);
            $this->registerMetadata($context);

            $result = new ProvisionResult(
                tenant: $context,
                path: $path,
                created: $created,
                bootstrapped: false,
                schemaVersion: null,
            );

            event(new TenantDatabaseCreated($result));

            return $result;
        } catch (Throwable $e) {
            throw new TenantProvisioningFailed('Failed to provision tenant database.', previous: $e);
        }
    }

    private function applyPragmas(string $path): void
    {
        $pragmas = (array) config('tenant-database.pragmas', []);
        $pdo = new PDO('sqlite:'.$path);

        foreach ($pragmas as $name => $value) {
            $normalized = is_bool($value) ? ($value ? 'ON' : 'OFF') : (string) $value;
            $pdo->exec(sprintf('PRAGMA %s = %s;', $name, $pdo->quote($normalized)));
        }
    }

    private function registerMetadata(TenantContext $context): void
    {
        $record = TenantDatabaseRecord::query()->create(
            [
                'tenant_key' => $context->tenantKey,
                'tenant_type' => $context->ownerType,
                'tenant_id' => (string) $context->ownerId,
                'driver' => 'sqlite',
                'database_path' => $context->databasePath,
                'status' => 'active',
            ],
        );
        if (! $record->exists) {
            throw new TenantProvisioningFailed('Tenant registration was not saved.');
        }
    }
}
