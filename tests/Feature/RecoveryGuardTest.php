<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use NexusScholar\LaravelTenantSqlite\Events\TenantDatabaseActivated;
use NexusScholar\LaravelTenantSqlite\Events\TenantDatabaseCreated;
use NexusScholar\LaravelTenantSqlite\Events\TenantDatabaseMigrated;
use NexusScholar\LaravelTenantSqlite\Exceptions\TenantActivationFailed;
use NexusScholar\LaravelTenantSqlite\Exceptions\TenantArchiveFailed;
use NexusScholar\LaravelTenantSqlite\Exceptions\TenantBackupFailed;
use NexusScholar\LaravelTenantSqlite\Exceptions\TenantMigrationFailed;
use NexusScholar\LaravelTenantSqlite\Exceptions\TenantProvisioningFailed;
use NexusScholar\LaravelTenantSqlite\Exceptions\TenantPurgeFailed;
use NexusScholar\LaravelTenantSqlite\Facades\TenantDatabase;
use NexusScholar\LaravelTenantSqlite\Models\TenantDatabaseRecord;
use NexusScholar\LaravelTenantSqlite\Tests\Fixtures\Models\TestUser;

it('never replaces a registered database during migration or provisioning', function (string $state): void {
    $user = TestUser::query()->create(['name' => 'Registered owner']);
    $result = TenantDatabase::provision($user);

    if ($state === 'missing') {
        expect(File::delete($result->path))->toBeTrue();
    } else {
        TenantDatabase::archive($user);
        if ($state === 'purged') {
            TenantDatabase::purge($user, true);
        }
    }

    $record = TenantDatabaseRecord::query()->sole();
    $before = $record->getRawOriginal();
    Event::fake([TenantDatabaseCreated::class, TenantDatabaseMigrated::class, TenantDatabaseActivated::class]);

    expect(fn () => TenantDatabase::migrate($record->tenant_key))->toThrow(TenantMigrationFailed::class)
        ->and(fn () => TenantDatabase::migrate($user, true))->toThrow(TenantMigrationFailed::class)
        ->and(fn () => TenantDatabase::provision($result->tenant))->toThrow(TenantProvisioningFailed::class)
        ->and(fn () => TenantDatabase::activate($user))->toThrow(TenantActivationFailed::class)
        ->and(is_file($result->path))->toBeFalse()
        ->and($record->refresh()->getRawOriginal())->toBe($before)
        ->and(TenantDatabase::current())->toBeNull();

    if ($state === 'archived') {
        expect(is_file($record->meta['archived_path']))->toBeTrue();
    }

    Event::assertNotDispatched(TenantDatabaseCreated::class);
    Event::assertNotDispatched(TenantDatabaseActivated::class);
    Event::assertNotDispatched(TenantDatabaseMigrated::class);
})->with(['missing', 'archived', 'purged']);

it('reuses a provisioned database without emitting a second creation event', function (): void {
    Event::fake([TenantDatabaseCreated::class]);
    $user = TestUser::query()->create(['name' => 'Repeat owner']);
    $first = TenantDatabase::provision($user);
    $again = TenantDatabase::provision($user);

    expect($again->created)->toBeFalse()
        ->and($again->path)->toBe($first->path)
        ->and(TenantDatabaseRecord::query()->count())->toBe(1);
    Event::assertDispatchedTimes(TenantDatabaseCreated::class, 1);
});

it('refuses a different file at a newly configured storage root', function (): void {
    $user = TestUser::query()->create(['name' => 'Relocated owner']);
    $first = TenantDatabase::provision($user);
    config(['tenant-database.base_path' => config('tenant-database.base_path').'-other']);
    $other = TenantDatabase::path($user);
    File::ensureDirectoryExists(dirname($other));
    File::put($other, '');

    expect(fn () => TenantDatabase::migrate($user))->toThrow(TenantActivationFailed::class)
        ->and(fn () => TenantDatabase::provision($user))->toThrow(TenantProvisioningFailed::class)
        ->and(fn () => TenantDatabase::backup($user))->toThrow(TenantBackupFailed::class)
        ->and(fn () => TenantDatabase::archive($user))->toThrow(TenantArchiveFailed::class)
        ->and(fn () => TenantDatabase::purge($user, true))->toThrow(TenantPurgeFailed::class)
        ->and(File::size($other))->toBe(0)
        ->and(TenantDatabaseRecord::query()->sole()->database_path)->toBe($first->path);
});
