<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use NexusScholar\LaravelTenantSqlite\Facades\TenantDatabase;
use NexusScholar\LaravelTenantSqlite\Models\TenantDatabaseRecord;
use NexusScholar\LaravelTenantSqlite\Tests\Fixtures\Models\TestUser;
use Symfony\Component\Console\Output\BufferedOutput;

it('refuses an unconfirmed or invalid reset before touching any selected tenant', function (): void {
    $user = TestUser::query()->create(['name' => 'Keep']);
    $key = TenantDatabase::provision($user)->tenant->tenantKey;
    TenantDatabase::migrate($user);
    TenantDatabase::run($user, fn () => DB::connection('tenant')->table('notes')->insert(['name' => 'Keep']));

    foreach ([
        [],
        ['--force' => true],
        ['--tenant' => [$key]],
        ['--tenant' => [$key, ''], '--force' => true],
        ['--tenant' => [$key, 'unknown'], '--force' => true],
    ] as $options) {
        expect(Artisan::call('tenant-database:migrate', ['--fresh' => true] + $options))->toBe(1);
    }

    expect(TenantDatabaseRecord::count())->toBe(1)
        ->and(TenantDatabase::run($user, fn () => DB::connection('tenant')->table('notes')->value('name')))->toBe('Keep');
});

it('resets only confirmed tenants once and preserves the other databases', function (): void {
    $first = TestUser::query()->create(['name' => 'First']);
    $second = TestUser::query()->create(['name' => 'Second']);
    $key = TenantDatabase::provision($first)->tenant->tenantKey;
    TenantDatabase::provision($second);

    expect(Artisan::call('tenant-database:migrate'))->toBe(0);
    foreach ([$first, $second] as $user) {
        TenantDatabase::run($user, fn () => DB::connection('tenant')->table('notes')->insert(['name' => 'Before']));
    }

    $output = new BufferedOutput();
    $result = Artisan::call('tenant-database:migrate', [
        '--tenant' => [$key, (string) $first->id],
        '--fresh' => true,
        '--force' => true,
    ], $output);

    $count = fn () => DB::connection('tenant')->table('notes')->count();
    expect($result)->toBe(0)
        ->and($output->fetch())->toContain('Success: 1, Failed: 0')
        ->and(TenantDatabase::run($first, $count))->toBe(0)
        ->and(TenantDatabase::run($second, $count))->toBe(1);
});

it('rejects ambiguous numeric owner IDs and inactive reset targets', function (): void {
    $user = TestUser::query()->create(['name' => 'Owner']);
    $key = TenantDatabase::provision($user)->tenant->tenantKey;
    $other = TenantDatabase::provision('another-owner')->tenant->tenantKey;
    TenantDatabaseRecord::where('tenant_key', $other)->update(['tenant_id' => (string) $user->id]);
    $options = ['--fresh' => true, '--force' => true];

    expect(Artisan::call('tenant-database:migrate', $options + ['--tenant' => [(string) $user->id]]))->toBe(1);

    TenantDatabaseRecord::where('tenant_key', $other)->update(['status' => 'archived']);
    expect(Artisan::call('tenant-database:migrate', $options + ['--tenant' => [$key, $other]]))->toBe(1)
        ->and(TenantDatabaseRecord::whereNotNull('last_migrated_at')->count())->toBe(0);
});
