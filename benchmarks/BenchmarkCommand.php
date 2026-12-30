<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Laravel\Ai\AiServiceProvider;
use NexusScholar\LaravelTenantSqlite\Facades\TenantDatabase;

final class BenchmarkCommand extends Command
{
    protected $signature = 'tenant-database:benchmark {--suite=core} {--tenants=100} {--iterations=100} {--output=}';

    protected $description = 'Time isolated SQLite workloads in an ephemeral application';

    public function handle(): int
    {
        $suite = $this->option('suite');
        $n = filter_var($this->option('tenants'), FILTER_VALIDATE_INT);
        $iterations = filter_var($this->option('iterations'), FILTER_VALIDATE_INT);
        $output = $this->option('output');
        if (! in_array($suite, ['core', 'jobs', 'lifecycle', 'scope'], true) || $n < 1 || $iterations < 1 || ! $output || file_exists($output)) {
            $this->error('Use core, jobs, scope or lifecycle, positive counts and a new --output path.');

            return self::INVALID;
        }
        if ($suite === 'jobs') {
            $consumer = getenv('BENCH_APP');
            if (! $consumer || ! class_exists(AiServiceProvider::class)) {
                throw new RuntimeException('Set BENCH_APP to the disposable AI consumer directory.');
            }
            foreach (['users', 'jobs'] as $table) {
                (require $consumer.'/database/migrations/0001_01_01_00000'.($table === 'users' ? 0 : 2).'_create_'.$table.'_table.php')->up();
            }
            foreach (glob($consumer.'/vendor/laravel/ai/database/migrations/*.php') as $file) {
                copy($file, database_path('migrations/tenant/'.basename($file)));
            }
        }
        $report = ['version' => 1, 'started_utc' => gmdate('c'), 'suite' => $suite, 'iterations' => $iterations,
            'environment' => ['os' => PHP_OS_FAMILY, 'php' => PHP_VERSION, 'laravel' => app()->version(),
                'sqlite' => DB::selectOne('select sqlite_version() as version')->version,
                'ai' => class_exists(AiServiceProvider::class) ? InstalledVersions::getPrettyVersion('laravel/ai') : null,
                'memory_limit' => ini_get('memory_limit'), 'opcache_cli' => ini_get('opcache.enable_cli'),
                'tenant_pragmas' => config('tenant-database.pragmas'), 'central_journal' => DB::selectOne('PRAGMA journal_mode')->journal_mode,
                'central_sync' => DB::selectOne('PRAGMA synchronous')->synchronous]];
        $start = hrtime(true);
        $run = require __DIR__.'/'.$suite.'.php';
        $report['results'] = $suite === 'core' ? $run($iterations, $n) : $run($iterations);
        $report['elapsed_s'] = (hrtime(true) - $start) / 1e9;
        $report['peak_php_bytes'] = memory_get_peak_usage(true);
        if (TenantDatabase::current() !== null || config()->has('database.connections.tenant')) {
            throw new RuntimeException('Benchmark retained a tenant scope.');
        }
        $json = json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES).PHP_EOL;
        $stream = fopen($output, 'xb');
        if (! $stream || fwrite($stream, $json) !== strlen($json) || ! fclose($stream)) {
            throw new RuntimeException('Could not save benchmark results.');
        }
        $this->info("Verified $suite in ".round($report['elapsed_s'], 3)." s. Saved $output");

        return self::SUCCESS;
    }
}
