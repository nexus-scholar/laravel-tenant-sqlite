<?php

declare(strict_types=1);

namespace NexusScholar\LaravelTenantSqlite\Console\Commands;

use NexusScholar\LaravelTenantSqlite\Contracts\ManagesTenantRecovery;
use NexusScholar\LaravelTenantSqlite\Support\RecoveryResult;

final class RestoreTenantDatabaseCommand extends RecoveryCommand
{
    protected $signature = 'tenant-database:restore {tenant} {path?} {--force : Confirm offline database replacement}';

    protected $description = 'Restore a matching snapshot or reactivate an archived tenant';

    protected function executeOperation(ManagesTenantRecovery $manager): RecoveryResult
    {
        return $manager->restore($this->argument('tenant'), $this->argument('path'), (bool) $this->option('force'));
    }
}
