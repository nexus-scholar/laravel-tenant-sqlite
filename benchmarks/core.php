<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use NexusScholar\LaravelTenantSqlite\Facades\TenantDatabase as Tenant;
use NexusScholar\LaravelTenantSqlite\Models\TenantDatabaseRecord;
use NexusScholar\LaravelTenantSqlite\Tests\Fixtures\Models\TenantNote;
use Symfony\Component\Console\Output\BufferedOutput;

return static function (int $iterations, int $n): array {
    $samples = [];
    $timed = static function (string $label, callable $action) use (&$samples) {
        $start = hrtime(true);
        $result = $action();
        $samples[$label][] = (hrtime(true) - $start) / 1e6;

        return $result;
    };
    $paths = [];
    for ($i = 0; $i < $n; $i++) {
        $key = 'bench-'.$i;
        $paths[$key] = $timed('provision', fn () => Tenant::provision($key))->path;
    }
    $storage = static function () use (&$paths) {
        clearstatcache();

        return ['registry_bytes' => filesize(DB::connection()->getDatabaseName()), 'tenant_bytes' => array_sum(array_map('filesize', $paths))];
    };
    $sizes['empty'] = $storage();
    foreach ($paths as $key => $path) {
        $timed('initial_migration', fn () => Tenant::migrate($key));
    }
    $sizes['initial'] = $storage();
    copy(__DIR__.'/upgrade.php', database_path('migrations/tenant/2026_12_01_000001_index_notes.php'));
    foreach (['upgrade_batch', 'noop_batch'] as $label) {
        $output = new BufferedOutput;
        $exit = $timed($label, fn () => Artisan::call('tenant-database:migrate', [], $output));
        if ($exit !== 0 || ! str_contains($output->fetch(), "Success: $n, Failed: 0")) {
            throw new RuntimeException("Failed $label");
        }
    }
    $sizes['upgraded'] = $storage();
    if (TenantDatabaseRecord::count() !== $n) {
        throw new RuntimeException('Registration count mismatch');
    }
    foreach ($paths as $key => $path) {
        $pdo = new PDO('sqlite:'.$path);
        if (! $pdo->query("SELECT count(*) FROM sqlite_master WHERE type='index' AND name='notes_name_index'")->fetchColumn()) {
            throw new RuntimeException("Missing index for $key");
        }
        $pdo->exec("INSERT INTO notes(name) VALUES ('$key')");
        unset($pdo);
    }
    $probe = static function (string $key) {
        if (TenantNote::findOrFail(1)->name !== $key) {
            throw new RuntimeException('Incorrect tenant row');
        }
    };
    $warm = min(10, $n);
    for ($i = 0; $i < $warm; $i++) {
        $key = "bench-$i";
        Tenant::run($key, fn () => $probe($key));
    }
    for ($i = 0; $i < $iterations; $i++) {
        $key = 'bench-'.($i % $n);
        $timed('scope', fn () => Tenant::run($key, static fn () => null));
        $timed('scoped_read', fn () => Tenant::run($key, fn () => $probe($key)));
        $timed('scoped_insert', fn () => Tenant::run($key, fn () => TenantNote::create(['name' => 'insert'])));
    }
    Tenant::run('bench-0', function () use ($iterations, $timed, $probe) {
        for ($i = 0; $i < $iterations; $i++) {
            $timed('open_read', fn () => $probe('bench-0'));
            $timed('open_insert', fn () => TenantNote::create(['name' => 'insert']));
        }
    });
    $rows = 0;
    foreach ($paths as $path) {
        $rows += (int) (new PDO('sqlite:'.$path))->query('select count(*) from notes')->fetchColumn();
    }
    if ($rows !== $n + 2 * $iterations) {
        throw new RuntimeException('Insert count mismatch');
    }

    return ['tenants' => $n, 'sizes' => $sizes, 'verified_rows' => $rows, 'warmup' => $warm, 'samples_ms' => $samples];
};
