<?php

declare(strict_types=1);

use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use NexusScholar\LaravelTenantSqlite\Contracts\BacksUpTenantDatabase;
use NexusScholar\LaravelTenantSqlite\Events\TenantDatabaseBackedUp;
use NexusScholar\LaravelTenantSqlite\Exceptions\TenantBackupFailed;
use NexusScholar\LaravelTenantSqlite\Facades\TenantDatabase;
use NexusScholar\LaravelTenantSqlite\Models\TenantDatabaseRecord;
use NexusScholar\LaravelTenantSqlite\Services\TenantDatabaseBackupManager;
use NexusScholar\LaravelTenantSqlite\Tests\Fixtures\Models\TestUser;

it('restores committed WAL rows from independent snapshots while a writer stays open', function (bool $zip): void {
    if ($zip && ! class_exists(ZipArchive::class)) {
        $this->markTestSkipped('ZIP extension unavailable.');
    }

    $this->freezeTime();
    $user = TestUser::create(['name' => 'Snapshot']);
    $tenant = TenantDatabase::provision($user)->tenant;
    TenantDatabase::run($user, function () use ($tenant, $zip) {
        $writer = DB::connection('tenant')->getPdo();
        expect($writer->query('PRAGMA journal_mode')->fetchColumn())->toBe('wal');
        $writer->exec('PRAGMA wal_autocheckpoint=0');
        $writer->exec('CREATE TABLE sample(id INTEGER PRIMARY KEY)');
        $writer->query('PRAGMA wal_checkpoint(TRUNCATE)')->fetchAll();
        $backups = app(BacksUpTenantDatabase::class);
        $writer->exec('INSERT INTO sample VALUES (1)');
        $first = $backups->backup($tenant, "O'Brien", $zip);
        $writer->exec('INSERT INTO sample VALUES (2)');
        $second = $backups->backup($tenant, "O'Brien", $zip);
        expect($first->path)->not->toBe($second->path);

        foreach ([1 => $first, 2 => $second] as $count => $backup) {
            $restore = $backup->path . '.restore';
            if ($zip) {
                $archive = new ZipArchive();
                expect($archive->open($backup->path))->toBeTrue();
                $bytes = $archive->getFromName(basename($tenant->databasePath));
                $archive->close();
                expect($bytes)->toBeString();
                file_put_contents($restore, $bytes);
            } else {
                copy($backup->path, $restore);
            }

            $copy = new PDO('sqlite:' . $restore);
            expect($copy->query('PRAGMA integrity_check')->fetchColumn())->toBe('ok')
                ->and($copy->query('SELECT COUNT(*) FROM sample')->fetchColumn())->toBe($count);
            unset($copy);
        }
        expect(glob(dirname($first->path) . '/*.part'))->toBe([]);
    });
})->with([false, true]);

it('cleans failed publications without recording a successful backup', function (): void {
    $tenant = TenantDatabase::provision(TestUser::create(['name' => 'Failed move']))->tenant;
    Event::fake([TenantDatabaseBackedUp::class]);
    $files = Mockery::mock(Filesystem::class)->makePartial();
    $files->shouldReceive('move')->once()->andReturnFalse();
    $service = new TenantDatabaseBackupManager($files);
    expect(fn () => $service->backup($tenant))->toThrow(TenantBackupFailed::class, 'publish');
    expect(File::allFiles(config('tenant-database.backup.directory')))->toBe([])
        ->and(TenantDatabaseRecord::first()->meta['last_backup_path'] ?? null)->toBeNull();
    Event::assertNotDispatched(TenantDatabaseBackedUp::class);
});

it('reports a canceled metadata update without announcing backup success', function (): void {
    $user = TestUser::create(['name' => 'Canceled update']);
    TenantDatabase::provision($user);
    Event::fake([TenantDatabaseBackedUp::class]);
    TenantDatabaseRecord::updating(fn () => false);
    expect(fn () => TenantDatabase::backup($user))->toThrow(TenantBackupFailed::class, 'metadata')
        ->and(TenantDatabaseRecord::first()->meta['last_backup_path'] ?? null)->toBeNull();
    Event::assertNotDispatched(TenantDatabaseBackedUp::class);
});
