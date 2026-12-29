<?php

declare(strict_types=1);

namespace NexusScholar\LaravelTenantSqlite\Support;

final readonly class RecoveryResult
{
    public function __construct(
        public TenantContext $tenant,
        public VerificationResult $source,
        public ?string $previousPath,
    ) {}
}
