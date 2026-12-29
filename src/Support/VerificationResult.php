<?php

declare(strict_types=1);

namespace NexusScholar\LaravelTenantSqlite\Support;

final readonly class VerificationResult
{
    public function __construct(
        public string $path,
        public string $format,
        public ?string $tenantKey,
        public string $sha256,
        public int $bytes,
        public int $tables,
    ) {}
}
