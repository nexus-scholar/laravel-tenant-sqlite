<?php

declare(strict_types=1);

namespace NexusScholar\LaravelTenantSqlite\Services;

use NexusScholar\LaravelTenantSqlite\Contracts\ActivatesTenantConnection;
use NexusScholar\LaravelTenantSqlite\Contracts\ArchivesTenantDatabase;
use NexusScholar\LaravelTenantSqlite\Contracts\BacksUpTenantDatabase;
use NexusScholar\LaravelTenantSqlite\Contracts\BuildsTenantDatabasePath;
use NexusScholar\LaravelTenantSqlite\Contracts\InspectsTenantDatabase;
use NexusScholar\LaravelTenantSqlite\Contracts\ManagesTenantRecovery;
use NexusScholar\LaravelTenantSqlite\Contracts\MigratesTenantDatabase;
use NexusScholar\LaravelTenantSqlite\Contracts\ProvisionsTenantDatabase;
use NexusScholar\LaravelTenantSqlite\Contracts\PurgesTenantDatabase;
use NexusScholar\LaravelTenantSqlite\Contracts\ResolvesTenant;
use NexusScholar\LaravelTenantSqlite\Contracts\TenantDatabaseManager;
use NexusScholar\LaravelTenantSqlite\Events\TenantDatabaseActivated;
use NexusScholar\LaravelTenantSqlite\Events\TenantDatabaseExported;
use NexusScholar\LaravelTenantSqlite\Events\TenantDatabaseImported;
use NexusScholar\LaravelTenantSqlite\Events\TenantDatabaseRestored;
use NexusScholar\LaravelTenantSqlite\Exceptions\TenantActivationFailed;
use NexusScholar\LaravelTenantSqlite\Exceptions\TenantMigrationFailed;
use NexusScholar\LaravelTenantSqlite\Exceptions\TenantRecoveryFailed;
use NexusScholar\LaravelTenantSqlite\Models\TenantDatabaseRecord;
use NexusScholar\LaravelTenantSqlite\Support\ArchiveResult;
use NexusScholar\LaravelTenantSqlite\Support\BackupResult;
use NexusScholar\LaravelTenantSqlite\Support\InspectionResult;
use NexusScholar\LaravelTenantSqlite\Support\MigrationResult;
use NexusScholar\LaravelTenantSqlite\Support\ProvisionResult;
use NexusScholar\LaravelTenantSqlite\Support\PurgeResult;
use NexusScholar\LaravelTenantSqlite\Support\RecoveryResult;
use NexusScholar\LaravelTenantSqlite\Support\TenantContext;
use NexusScholar\LaravelTenantSqlite\Support\VerificationResult;
use Throwable;

class TenantManager implements ManagesTenantRecovery, TenantDatabaseManager
{
    private ?TenantContext $currentTenant = null;

    public function __construct(
        private readonly TenantArtifacts $artifacts,
        private readonly TenantRecovery $recovery,
        private readonly ResolvesTenant $resolver,
        private readonly BuildsTenantDatabasePath $pathBuilder,
        private readonly ProvisionsTenantDatabase $provisioner,
        private readonly InspectsTenantDatabase $inspector,
        private readonly MigratesTenantDatabase $migrator,
        private readonly BacksUpTenantDatabase $backups,
        private readonly ArchivesTenantDatabase $archiver,
        private readonly PurgesTenantDatabase $purger,
        private readonly ActivatesTenantConnection $connectionManager,
    ) {}

    public function provision(mixed $tenant): ProvisionResult
    {
        $context = $this->resolveContext($tenant);

        return $this->provisioner->provision($context);
    }

    public function activate(mixed $tenant): TenantContext
    {
        $context = $this->resolveContext($tenant);
        $previous = $this->currentTenant;
        $this->switchTo($context);

        try {
            event(new TenantDatabaseActivated($context));
        } catch (Throwable $e) {
            $this->restoreScope($previous);
            throw new TenantActivationFailed('Tenant activation listener failed.', previous: $e);
        }

        return $context;
    }

    public function deactivate(): void
    {
        if ($this->currentTenant !== null) {
            $this->connectionManager->deactivate($this->currentTenant->connectionName);
            $this->currentTenant = null;
        }
    }

    public function migrate(mixed $tenant, bool $fresh = false, bool $seed = false): MigrationResult
    {
        $context = $this->resolveContext($tenant);

        if (! is_file($context->databasePath)) {
            if (TenantDatabaseRecord::query()->where('tenant_key', $context->tenantKey)->exists()) {
                throw new TenantMigrationFailed('Registered tenant database is missing. Restore it before migrating.');
            }

            if (! config('tenant-database.auto_provision', true)) {
                throw new TenantMigrationFailed('Automatic provisioning is disabled. Provision the tenant before migrating.');
            }

            $this->provisioner->provision($context);
        }

        return $this->run($context, fn () => $this->migrator->migrate($context, $fresh, $seed));
    }

    public function inspect(mixed $tenant): InspectionResult
    {
        return $this->inspector->inspect($this->resolveContext($tenant));
    }

    public function backup(mixed $tenant, ?string $name = null): BackupResult
    {
        return $this->backups->backup($this->resolveContext($tenant), $name);
    }

    public function snapshot(mixed $tenant, ?string $name = null): BackupResult
    {
        return $this->backup($tenant, $name);
    }

    public function verifyBackup(string $path): VerificationResult
    {
        return $this->verify($path);
    }

    public function verify(string $path): VerificationResult
    {
        return $this->artifacts->verify($path);
    }

    public function export(mixed $tenant): VerificationResult
    {
        $context = $this->recoveryContext($tenant);
        $this->guardActivation($context);
        $result = $this->artifacts->export($context);
        event(new TenantDatabaseExported($result));

        return $result;
    }

    private function recoveryContext(mixed $tenant): TenantContext
    {
        if ((is_int($tenant) || (is_string($tenant) && ctype_digit($tenant)))
            && TenantDatabaseRecord::query()->where('tenant_id', (string) (int) $tenant)->count() > 1) {
            throw new TenantRecoveryFailed('Ambiguous owner ID. Use a tenant key.');
        }

        return $this->resolveContext($tenant);
    }

    public function restore(mixed $tenant, ?string $path = null, bool $force = false): RecoveryResult
    {
        if (! $force || $this->currentTenant !== null) {
            throw new TenantRecoveryFailed('Restore requires --force and no active tenant scope.');
        }
        $result = $this->recovery->apply($this->recoveryContext($tenant), $path, false);
        event(new TenantDatabaseRestored($result));

        return $result;
    }

    public function import(mixed $tenant, string $path): RecoveryResult
    {
        if ($this->currentTenant !== null) {
            throw new TenantRecoveryFailed('End the active tenant scope before importing.');
        }
        $result = $this->recovery->apply($this->recoveryContext($tenant), $path, true);
        event(new TenantDatabaseImported($result));

        return $result;
    }

    public function archive(mixed $tenant): ArchiveResult
    {
        $context = $this->resolveContext($tenant);
        $this->deactivateIfCurrent($context->tenantKey);

        return $this->archiver->archive($context);
    }

    public function purge(mixed $tenant, bool $force = false): PurgeResult
    {
        $context = $this->resolveContext($tenant);
        $this->deactivateIfCurrent($context->tenantKey);

        return $this->purger->purge($context, $force);
    }

    public function path(mixed $tenant): string
    {
        return $this->resolveContext($tenant)->databasePath;
    }

    public function exists(mixed $tenant): bool
    {
        return is_file($this->path($tenant));
    }

    public function current(): ?TenantContext
    {
        return $this->currentTenant;
    }

    public function run(mixed $tenant, callable $callback): mixed
    {
        $previous = $this->currentTenant;
        $this->activate($tenant);

        try {
            return $callback();
        } finally {
            $this->restoreScope($previous);
        }
    }

    private function switchTo(TenantContext $context): void
    {
        $this->guardActivation($context);
        $previous = $this->currentTenant;
        // Re-entering the same tenant must preserve the caller's connection and transaction.
        if ($previous?->tenantKey !== $context->tenantKey
            || $previous->connectionName !== $context->connectionName
            || $previous->databasePath !== $context->databasePath) {
            $this->connectionManager->activate($context);
            if ($previous !== null && $previous->connectionName !== $context->connectionName) {
                $this->connectionManager->deactivate($previous->connectionName);
            }
        }
        $this->currentTenant = $context;
    }

    private function restoreScope(?TenantContext $previous): void
    {
        if ($previous === null) {
            $this->deactivate();

            return;
        }

        // Restoration must not re-enter a failing activation listener.
        try {
            $this->switchTo($previous);
        } catch (Throwable $e) {
            $this->deactivate();
            throw $e;
        }
    }

    private function resolveContext(mixed $tenant): TenantContext
    {
        $context = $this->resolver->resolve($tenant);

        return new TenantContext(
            tenantKey: $context->tenantKey,
            ownerType: $context->ownerType,
            ownerId: $context->ownerId,
            databasePath: $this->pathBuilder->build($context->tenantKey),
            connectionName: $context->connectionName,
        );
    }

    private function deactivateIfCurrent(string $tenantKey): void
    {
        if ($this->currentTenant?->tenantKey === $tenantKey) {
            $this->deactivate();
        }
    }

    private function guardActivation(TenantContext $context): void
    {
        $record = TenantDatabaseRecord::query()->where('tenant_key', $context->tenantKey)->first();

        if ($record !== null && $record->status !== 'active') {
            throw new TenantActivationFailed('Tenant database is archived or purged, or otherwise inactive.');
        }

        if ($record !== null && $record->database_path !== $context->databasePath) {
            throw new TenantActivationFailed('Tenant database path differs from its registration.');
        }

        if (! is_file($context->databasePath)) {
            throw new TenantActivationFailed('Tenant database is missing. Provision a new tenant or restore its registered file.');
        }
    }
}
