<?php

declare(strict_types=1);

use NexusScholar\LaravelTenantSqlite\Facades\TenantDatabase as Tenant;
use NexusScholar\LaravelTenantSqlite\Tests\Fixtures\Models\TenantNote;

// Paired same-file control. Both arms include all activation and cleanup work.
return static function (int $iterations): array {
    $key = 'paired';
    Tenant::migrate($key);
    Tenant::run($key, fn () => TenantNote::create(['name' => 'expected']));
    $read = static function () {
        if (TenantNote::findOrFail(1)->name !== 'expected') {
            throw new RuntimeException('Wrong row');
        }
    };
    $loop = static function (callable $fn): void {
        for ($i = 0; $i < 10; $i++) {
            $fn();
        }
    };
    $cases = [
        'reopen' => fn () => $loop(fn () => Tenant::run($key, $read)),
        'grouped' => fn () => Tenant::run($key, fn () => $loop($read)),
    ];
    foreach ($cases as $fn) {
        $fn();
    }
    for ($i = 0; $i < $iterations; $i++) {
        foreach ($i % 2 === 0 ? $cases : array_reverse($cases) as $name => $fn) {
            $start = hrtime(true);
            $fn();
            $timings[$name][] = (hrtime(true) - $start) / 1e6;
            if (Tenant::current() !== null || config()->has('database.connections.tenant')) {
                throw new RuntimeException('Leaked scope');
            }
        }
    }

    return ['reads_per_batch' => 10, 'warmup_batches_per_arm' => 1, 'order' => 'alternating, reopen first', 'samples_ms' => $timings];
};
