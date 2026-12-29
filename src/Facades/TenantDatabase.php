<?php

declare(strict_types=1);

namespace NexusScholar\LaravelTenantSqlite\Facades;

use Illuminate\Support\Facades\Facade;
use NexusScholar\LaravelTenantSqlite\Contracts\TenantDatabaseManager;

/**
 * @method static mixed run(mixed $tenant, callable $callback)
 *
 * @mixin TenantDatabaseManager
 */
class TenantDatabase extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return 'tenant-database.manager';
    }
}
