<?php

declare(strict_types=1);

namespace NexusScholar\LaravelTenantSqlite\Console\Commands;

use NexusScholar\LaravelTenantSqlite\Contracts\ManagesTenantRecovery;
use NexusScholar\LaravelTenantSqlite\Support\VerificationResult;

final class ExportTenantDatabaseCommand extends RecoveryCommand
{
    protected $signature = 'tenant-database:export {tenant}';

    protected $description = 'Export a portable tenant snapshot with a manifest';

    protected function executeOperation(ManagesTenantRecovery $manager): VerificationResult
    {
        return $manager->export($this->argument('tenant'));
    }
}
