<?php

declare(strict_types=1);

namespace NexusScholar\LaravelTenantSqlite\Events;

use NexusScholar\LaravelTenantSqlite\Support\RecoveryResult;

final readonly class TenantDatabaseImported
{
    public function __construct(public RecoveryResult $result) {}
}
