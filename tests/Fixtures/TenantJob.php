<?php

declare(strict_types=1);

namespace NexusScholar\LaravelTenantSqlite\Tests\Fixtures;

use NexusScholar\LaravelTenantSqlite\Concerns\InteractsWithTenantDatabase;

final class TenantJob
{
    use InteractsWithTenantDatabase;
}
