<?php

declare(strict_types=1);

namespace NexusScholar\LaravelTenantSqlite\Console\Commands;

use NexusScholar\LaravelTenantSqlite\Contracts\ManagesTenantRecovery;
use NexusScholar\LaravelTenantSqlite\Support\RecoveryResult;

final class ImportTenantDatabaseCommand extends RecoveryCommand
{
    protected $signature = 'tenant-database:import {tenant} {path}';

    protected $description = 'Import a portable export into a new tenant';

    protected function executeOperation(ManagesTenantRecovery $manager): RecoveryResult
    {
        return $manager->import($this->argument('tenant'), $this->argument('path'));
    }
}
