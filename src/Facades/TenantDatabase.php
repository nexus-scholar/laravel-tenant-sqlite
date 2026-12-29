<?php

declare(strict_types=1);

namespace NexusScholar\LaravelTenantSqlite\Facades;

use Illuminate\Support\Facades\Facade;
use NexusScholar\LaravelTenantSqlite\Contracts\ManagesTenantRecovery;
use NexusScholar\LaravelTenantSqlite\Contracts\TenantDatabaseManager;

/**
 * @method static mixed run(mixed $tenant, callable $callback)
 *
 * @mixin TenantDatabaseManager
 * @mixin ManagesTenantRecovery
 */
class TenantDatabase extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return 'tenant-database.manager';
    }
}
