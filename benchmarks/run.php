<?php

declare(strict_types=1);

// Each child exits before the next workload starts. Keep the caller's environment intact.
$dir = $argv[1] ?? '';
$consumer = realpath($argv[2] ?? '');
if ($dir === '' || ! isset($argv[2]) || ! $consumer || ! is_file($consumer.'/vendor/laravel/ai/composer.json')) {
    throw new InvalidArgumentException('Usage: php benchmarks/run.php NEW_DIRECTORY AI_CONSUMER_DIRECTORY');
}
if (file_exists($dir) || ! mkdir($dir, 0700, true)) {
    throw new RuntimeException('Supply a new output directory.');
}
$dir = realpath($dir);
function executeBench(array $args, ?string $jsonPath = null, ?string $consumer = null): void
{
    $env = getenv();
    unset($env['BENCH_APP']);
    if ($consumer !== null) {
        $env['BENCH_APP'] = $consumer;
    }
    $io = [STDIN, $jsonPath === null ? STDOUT : ['file', $jsonPath, 'x'], STDERR];
    $proc = proc_open([PHP_BINARY, '-d', 'memory_limit=512M', ...$args], $io, $pipes, __DIR__, $env);
    if (! $proc || proc_close($proc) !== 0) {
        throw new RuntimeException('Benchmark failed: '.implode(' ', $args));
    }
}
$smoke = ($argv[3] ?? null) === '--smoke';
$cases = $smoke ? [['core', 3, 5], ['lifecycle', 1, 1], ['jobs', 1, 6], ['scope', 1, 2]] : [['core', 100, 1000], ['core', 1000, 1000], ['lifecycle', 1, 5], ['jobs', 1, 1000], ['scope', 1, 100]];
foreach ($cases as [$suite,$n,$iterations]) {
    $name = $suite === 'core' ? "core-$n" : $suite;
    executeBench(['artisan', 'tenant-database:benchmark', "--suite=$suite", "--tenants=$n", "--iterations=$iterations", "--output=$dir/$name.json"], null, $suite === 'jobs' ? $consumer : null);
}
foreach ([1, 4] as $workers) {
    foreach (range(1, $smoke ? 1 : 4) as $trial) {
        $cmd = ['contention.php', "--workers=$workers", $smoke ? '--iterations=20' : '--iterations=2000'];
        if ($trial % 2 === 0) {
            $cmd[] = '--independent-first';
        }
        executeBench($cmd, "$dir/writers-$workers-$trial.json");
    }
}
if ($smoke) {
    exit(0);
}
executeBench(['summarize.php', $dir], "$dir/summary.json");
executeBench(['report.php', "$dir/summary.json"], "$dir/report.html");
echo "Saved $dir/summary.json\n";
