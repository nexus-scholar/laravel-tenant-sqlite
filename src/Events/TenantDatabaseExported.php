<?php

declare(strict_types=1);

namespace NexusScholar\LaravelTenantSqlite\Events;

use NexusScholar\LaravelTenantSqlite\Support\VerificationResult;

final readonly class TenantDatabaseExported
{
    public function __construct(public VerificationResult $result) {}
}
