<?php

declare(strict_types=1);

use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use NexusScholar\LaravelTenantSqlite\Contracts\BacksUpTenantDatabase;
use NexusScholar\LaravelTenantSqlite\Events\TenantDatabaseExported;
use NexusScholar\LaravelTenantSqlite\Events\TenantDatabaseImported;
use NexusScholar\LaravelTenantSqlite\Events\TenantDatabaseRestored;
use NexusScholar\LaravelTenantSqlite\Exceptions\TenantRecoveryFailed;
use NexusScholar\LaravelTenantSqlite\Facades\TenantDatabase as Tenants;
use NexusScholar\LaravelTenantSqlite\Models\TenantDatabaseRecord;
use NexusScholar\LaravelTenantSqlite\Services\TenantArtifacts;
use NexusScholar\LaravelTenantSqlite\Services\TenantRecovery;
use NexusScholar\LaravelTenantSqlite\Tests\Fixtures\Models\TenantNote;

beforeEach(function () {
    Tenants::migrate('alpha');
    Tenants::run('alpha', fn () => TenantNote::create(['name' => 'first']));
});

function recoveryNotes(string $key): array
{
    return Tenants::run($key, fn () => TenantNote::pluck('name')->all());
}

it('restores local snapshots and keeps a usable pre-restore database', function (bool $zip) {
    $ctx = Tenants::run('alpha', fn () => Tenants::current());
    $backup = app(BacksUpTenantDatabase::class)->backup($ctx, null, $zip);
    $check = Tenants::verify($backup->path);
    expect($check->format)->toBe($zip ? 'zip' : 'sqlite')->and($check->tables)->toBeGreaterThan(0);
    Tenants::run('alpha', fn () => TenantNote::create(['name' => 'second']));
    $old = hash_file('sha256', $ctx->databasePath);
    Event::fake([TenantDatabaseRestored::class]);
    $result = Tenants::restore('alpha', $backup->path, true);
    expect(hash_file('sha256', $result->previousPath))->toBe($old)
        ->and(recoveryNotes('alpha'))->toBe(['first'])
        ->and(TenantDatabaseRecord::sole()->meta['recovery']['sha256'])->toBe($check->sha256);
    Event::assertDispatchedTimes(TenantDatabaseRestored::class, 1);
})->with([false, true]);

it('imports a portable export into a new independent tenant', function () {
    Event::fake([TenantDatabaseExported::class, TenantDatabaseImported::class]);
    $artifact = Tenants::export('alpha');
    $moved = dirname($artifact->path).'/../portable.zip';
    File::move($artifact->path, $moved);
    expect(Tenants::verify($moved)->tenantKey)->toBe('alpha');
    $result = Tenants::import('beta', $moved);
    expect($result->tenant->tenantKey)->toBe('beta')->and(recoveryNotes('beta'))->toBe(['first']);
    Tenants::run('beta', fn () => TenantNote::query()->delete());
    expect(recoveryNotes('alpha'))->toBe(['first'])
        ->and(fn () => Tenants::import('beta', $moved))->toThrow(TenantRecoveryFailed::class)
        ->and(fn () => Tenants::restore('beta', $moved, true))->toThrow(TenantRecoveryFailed::class)
        ->and(recoveryNotes('beta'))->toBe([]);
    Event::assertDispatchedTimes(TenantDatabaseExported::class, 1);
    Event::assertDispatchedTimes(TenantDatabaseImported::class, 1);
});

it('recovers a missing registered file and reactivates an archive without consuming it', function () {
    $backup = Tenants::backup('alpha');
    File::delete(Tenants::path('alpha'));
    expect(Tenants::restore('alpha', $backup->path, true)->previousPath)->toBeNull();
    $archive = Tenants::archive('alpha');
    $this->artisan('tenant-database:restore', ['tenant' => 'alpha', '--force' => true])->assertSuccessful();
    $record = TenantDatabaseRecord::sole();
    expect($record->status)->toBe('active')->and($record->archived_at)->toBeNull()
        ->and(is_file($record->meta['previous_archive']))->toBeTrue()
        ->and(recoveryNotes('alpha'))->toBe(['first']);
});

it('preserves bytes and metadata on a rejected save', function () {
    $backup = Tenants::backup('alpha');
    Tenants::run('alpha', fn () => TenantNote::create(['name' => 'second']));
    $path = Tenants::path('alpha');
    $digest = hash_file('sha256', $path);
    $before = TenantDatabaseRecord::sole()->meta;
    Event::fake([TenantDatabaseRestored::class]);
    TenantDatabaseRecord::updating(fn () => false);
    expect(fn () => Tenants::restore('alpha', $backup->path, true))->toThrow(TenantRecoveryFailed::class, 'rejected')
        ->and(hash_file('sha256', $path))->toBe($digest)
        ->and(TenantDatabaseRecord::sole()->meta)->toBe($before)
        ->and(glob($path.'.*.part'))->toBe([])
        ->and(recoveryNotes('alpha'))->toBe(['first', 'second']);
    Event::assertNotDispatched(TenantDatabaseRestored::class);
});

it('rejects corrupt, mismatched and unconfirmed inputs before replacement', function () {
    $backup = Tenants::backup('alpha');
    $bad = $backup->path.'.bad';
    file_put_contents($bad, 'not a database');
    Tenants::migrate('beta');
    $foreign = Tenants::backup('beta');
    expect(fn () => Tenants::restore('alpha', $backup->path))->toThrow(TenantRecoveryFailed::class, 'force')
        ->and(fn () => Tenants::restore('alpha', $bad, true))->toThrow(TenantRecoveryFailed::class)
        ->and(fn () => Tenants::restore('alpha', $foreign->path, true))->toThrow(TenantRecoveryFailed::class, 'match')
        ->and(fn () => Tenants::import('new', $backup->path))->toThrow(TenantRecoveryFailed::class, 'export')
        ->and(fn () => Tenants::run('alpha', fn () => Tenants::restore('alpha', $backup->path, true)))->toThrow(TenantRecoveryFailed::class, 'scope')
        ->and(TenantDatabaseRecord::count())->toBe(2)
        ->and(recoveryNotes('alpha'))->toBe(['first']);
    $this->artisan('tenant-database:verify', ['path' => $bad])->assertFailed();
    $this->artisan('tenant-database:restore', ['tenant' => 'alpha', 'path' => $backup->path])->assertFailed();
});

it('rejects an altered export and a purged destination', function () {
    $export = Tenants::export('alpha');
    $zip = new ZipArchive;
    $zip->open($export->path);
    $manifest = json_decode($zip->getFromName('manifest.json'), true);
    $manifest['sha256'] = str_repeat('0', 64);
    $zip->addFromString('manifest.json', json_encode($manifest));
    $zip->close();
    expect(fn () => Tenants::import('beta', $export->path))->toThrow(TenantRecoveryFailed::class, 'checksum')
        ->and(Tenants::exists('beta'))->toBeFalse();
    $backup = Tenants::backup('alpha');
    Tenants::purge('alpha', true);
    expect(fn () => Tenants::restore('alpha', $backup->path, true))->toThrow(TenantRecoveryFailed::class)
        ->and(Tenants::exists('alpha'))->toBeFalse();
});

it('round trips all four commands', function () {
    $this->artisan('tenant-database:export', ['tenant' => 'alpha'])->assertSuccessful();
    $path = glob(config('tenant-database.backup.directory').'/alpha/*-export.zip')[0];
    $this->artisan('tenant-database:verify', ['path' => $path])->assertSuccessful()->expectsOutputToContain('SQLite SHA-256');
    $this->artisan('tenant-database:import', ['tenant' => 'gamma', 'path' => $path])->assertSuccessful();
    Tenants::run('alpha', fn () => TenantNote::query()->delete());
    $this->artisan('tenant-database:restore', ['tenant' => 'alpha', 'path' => $path, '--force' => true])->assertSuccessful();
    expect(recoveryNotes('alpha'))->toBe(['first'])->and(recoveryNotes('gamma'))->toBe(['first']);
});

it('recovers the last retained copy and refuses recovery while locked or journaled', function () {
    $backup = Tenants::snapshot('alpha');
    expect(Tenants::verifyBackup($backup->path)->format)->toBe('sqlite');
    $path = Tenants::path('alpha');
    $lock = fopen($path.'.recovery.lock', 'c');
    flock($lock, LOCK_EX);
    try {
        expect(fn () => Tenants::restore('alpha', $backup->path, true))->toThrow(TenantRecoveryFailed::class, 'lock');
    } finally {
        fclose($lock);
    }
    touch($path.'-wal');
    expect(fn () => Tenants::restore('alpha', $backup->path, true))->toThrow(TenantRecoveryFailed::class, 'sidecars');
    unlink($path.'-wal');
    Tenants::run('alpha', fn () => TenantNote::create(['name' => 'second']));
    $result = Tenants::restore('alpha', $backup->path, true);
    Tenants::restore('alpha', $result->previousPath, true);
    expect(recoveryNotes('alpha'))->toBe(['first', 'second']);
});

it('rolls back a failed staged file move and removes the incomplete file', function () {
    $backup = Tenants::backup('alpha');
    $path = Tenants::path('alpha');
    $digest = hash_file('sha256', $path);
    $files = Mockery::mock(Filesystem::class)->makePartial();
    $files->shouldReceive('move')->times(3)->andReturnUsing(fn ($from, $to) => str_ends_with($from, '.part') ? false : rename($from, $to));
    $recovery = new TenantRecovery(app(TenantArtifacts::class), $files);
    expect(fn () => $recovery->apply($backup->tenant, $backup->path, false))->toThrow(TenantRecoveryFailed::class, 'install')
        ->and(hash_file('sha256', $path))->toBe($digest)
        ->and(glob($path.'.*.part'))->toBe([])
        ->and(glob($path.'.*.previous'))->toBe([]);
});

it('reports archived and missing files without recreating databases', function () {
    Tenants::archive('alpha');
    Tenants::migrate('beta');
    $this->artisan('tenant-database:stats')->expectsOutput('Registered: 2')->expectsOutput('archived: 1')->assertSuccessful();
    File::delete(Tenants::path('beta'));
    $this->artisan('tenant-database:stats')->expectsOutput('Missing files: 1')->assertFailed();
    expect(Tenants::exists('beta'))->toBeFalse();
});
