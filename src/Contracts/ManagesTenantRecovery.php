<?php

declare(strict_types=1);

namespace NexusScholar\LaravelTenantSqlite\Contracts;

use NexusScholar\LaravelTenantSqlite\Support\BackupResult;
use NexusScholar\LaravelTenantSqlite\Support\RecoveryResult;
use NexusScholar\LaravelTenantSqlite\Support\VerificationResult;

interface ManagesTenantRecovery
{
    public function snapshot(mixed $tenant, ?string $name = null): BackupResult;

    public function verifyBackup(string $path): VerificationResult;

    public function verify(string $path): VerificationResult;

    public function export(mixed $tenant): VerificationResult;

    public function restore(mixed $tenant, ?string $path = null, bool $force = false): RecoveryResult;

    public function import(mixed $tenant, string $path): RecoveryResult;
}
