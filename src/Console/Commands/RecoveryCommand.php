<?php

declare(strict_types=1);

namespace NexusScholar\LaravelTenantSqlite\Console\Commands;

use Illuminate\Console\Command;
use NexusScholar\LaravelTenantSqlite\Contracts\ManagesTenantRecovery;
use NexusScholar\LaravelTenantSqlite\Support\RecoveryResult;
use NexusScholar\LaravelTenantSqlite\Support\VerificationResult;
use Throwable;

abstract class RecoveryCommand extends Command
{
    abstract protected function executeOperation(ManagesTenantRecovery $manager): RecoveryResult|VerificationResult;

    public function handle(ManagesTenantRecovery $manager): int
    {
        try {
            $result = $this->executeOperation($manager);
            if ($result instanceof RecoveryResult) {
                $this->info('Active tenant: '.$result->tenant->tenantKey);
                if ($result->previousPath !== null) {
                    $this->line('Previous database: '.$result->previousPath);
                }
                $result = $result->source;
            }
            $this->info('Verified: '.$result->path);
            $this->line('Format: '.$result->format.' | Source tenant: '.($result->tenantKey ?? 'unrecorded'));
            $this->line('Tables: '.$result->tables.' | Bytes: '.$result->bytes);
            $this->line('SQLite SHA-256: '.$result->sha256);

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }
}
