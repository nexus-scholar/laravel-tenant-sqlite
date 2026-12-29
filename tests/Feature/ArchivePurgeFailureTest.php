<?php

declare(strict_types=1);

use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Event;
use NexusScholar\LaravelTenantSqlite\Events\TenantDatabaseArchived;
use NexusScholar\LaravelTenantSqlite\Events\TenantDatabasePurged;
use NexusScholar\LaravelTenantSqlite\Exceptions\TenantArchiveFailed;
use NexusScholar\LaravelTenantSqlite\Exceptions\TenantPurgeFailed;
use NexusScholar\LaravelTenantSqlite\Facades\TenantDatabase;
use NexusScholar\LaravelTenantSqlite\Models\TenantDatabaseRecord;
use NexusScholar\LaravelTenantSqlite\Services\TenantDatabaseArchiver;
use NexusScholar\LaravelTenantSqlite\Services\TenantDatabasePurger;
use NexusScholar\LaravelTenantSqlite\Tests\Fixtures\Models\TestUser;

it('does not report an archive when the move returns false', function (): void {
    $user = TestUser::query()->create(['name' => 'Move failure']);
    $tenant = TenantDatabase::provision($user)->tenant;
    $record = TenantDatabaseRecord::query()->sole();
    $before = $record->getAttributes();
    Event::fake([TenantDatabaseArchived::class]);
    $files = Mockery::mock(Filesystem::class)->makePartial();
    $files->shouldReceive('move')->once()->andReturnFalse();

    expect(fn () => (new TenantDatabaseArchiver($files))->archive($tenant))
        ->toThrow(TenantArchiveFailed::class, 'Failed to move');

    expect(is_file($tenant->databasePath))->toBeTrue()
        ->and($record->refresh()->getAttributes())->toBe($before);
    Event::assertNotDispatched(TenantDatabaseArchived::class);
});

it('does not report a purge when deleting an archive returns false', function (): void {
    $user = TestUser::query()->create(['name' => 'Delete failure']);
    $tenant = TenantDatabase::provision($user)->tenant;
    $archive = TenantDatabase::archive($user);
    $record = TenantDatabaseRecord::query()->sole();
    $before = $record->getAttributes();
    Event::fake([TenantDatabasePurged::class]);
    $files = Mockery::mock(Filesystem::class)->makePartial();
    $files->shouldReceive('delete')->with($archive->path)->once()->andReturnFalse();

    expect(fn () => (new TenantDatabasePurger($files))->purge($tenant, true))
        ->toThrow(TenantPurgeFailed::class, 'Failed to delete');

    expect(is_file($archive->path))->toBeTrue()
        ->and($record->refresh()->getAttributes())->toBe($before);
    Event::assertNotDispatched(TenantDatabasePurged::class);
});

it('requires a quiescent SQLite file before archive or purge', function (): void {
    $user = TestUser::query()->create(['name' => 'Live WAL']);
    $path = TenantDatabase::provision($user)->path;
    $writer = new PDO('sqlite:' . $path);
    $writer->exec('CREATE TABLE committed (id INTEGER PRIMARY KEY)');
    $writer->exec('INSERT INTO committed VALUES (1)');
    Event::fake([TenantDatabaseArchived::class, TenantDatabasePurged::class]);

    try {
        expect(is_file($path . '-wal'))->toBeTrue();
        expect(fn () => TenantDatabase::archive($user))->toThrow(TenantArchiveFailed::class, 'sidecar');
        expect(fn () => TenantDatabase::purge($user, true))->toThrow(TenantPurgeFailed::class, 'sidecar');
        expect(is_file($path))->toBeTrue()
            ->and(TenantDatabaseRecord::query()->sole()->status)->toBe('active');
        Event::assertNotDispatched(TenantDatabaseArchived::class);
        Event::assertNotDispatched(TenantDatabasePurged::class);
    } finally {
        $writer = null;
    }

    $archive = TenantDatabase::archive($user);
    $restored = new PDO('sqlite:' . $archive->path);
    expect($restored->query('SELECT id FROM committed')->fetchColumn())->toBe(1);
});

it('fails archive command when tenant database file is already moved', function (): void {
    $user = TestUser::query()->create(['name' => 'Archive Missing Source']);

    TenantDatabase::provision($user);
    TenantDatabase::migrate($user);
    TenantDatabase::archive($user);

    expect(fn () => $this->artisan('tenant-database:archive', [
        'tenant' => (string) $user->getKey(),
    ]))->toThrow(TenantArchiveFailed::class, 'missing tenant database');
});

it('fails purge command with force when the tenant file is already purged', function (): void {
    $user = TestUser::query()->create(['name' => 'Double Purge']);

    TenantDatabase::provision($user);
    TenantDatabase::migrate($user);
    TenantDatabase::archive($user);
    TenantDatabase::purge($user, true);

    $this->artisan('tenant-database:purge', [
        'tenant' => (string) $user->getKey(),
        '--force' => true,
    ])
        ->assertExitCode(1)
        ->expectsOutputToContain('missing tenant database file');
});


