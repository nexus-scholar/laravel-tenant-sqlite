<?php

declare(strict_types=1);

namespace NexusScholar\LaravelTenantSqlite\Console\Commands;

use NexusScholar\LaravelTenantSqlite\Contracts\ManagesTenantRecovery;
use NexusScholar\LaravelTenantSqlite\Support\VerificationResult;

final class VerifyTenantDatabaseCommand extends RecoveryCommand
{
    protected $signature = 'tenant-database:verify {path}';

    protected $description = 'Check SQLite integrity and export metadata';

    protected function executeOperation(ManagesTenantRecovery $manager): VerificationResult
    {
        return $manager->verify($this->argument('path'));
    }
}
