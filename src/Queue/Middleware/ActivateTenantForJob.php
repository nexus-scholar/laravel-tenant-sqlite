<?php

declare(strict_types=1);

namespace NexusScholar\LaravelTenantSqlite\Queue\Middleware;

use NexusScholar\LaravelTenantSqlite\Facades\TenantDatabase;

class ActivateTenantForJob
{
    public function handle(mixed $job, callable $next): mixed
    {
        if (! isset($job->tenantKey)) {
            return $next($job);
        }

        return TenantDatabase::run($job->tenantKey, fn () => $next($job));
    }
}
