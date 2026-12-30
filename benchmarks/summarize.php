<?php

declare(strict_types=1);

// php benchmarks/summarize.php benchmarks/results > summary.json
$dir = $argv[1] ?? __DIR__.'/results';
$report = ['unit' => 'ms unless otherwise labelled', 'percentile' => 'nearest rank; ordinary median for even trial totals', 'inputs' => []];
function readResult(string $key): array
{
    global $dir,$report;
    $path = $dir.'/'.$key.'.json';
    $report['inputs'][$key] = hash_file('sha256', $path);

    return json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
}
function stats(array $values): array
{
    sort($values, SORT_NUMERIC);
    $n = count($values);
    if (! $n || $values[0] < 0) {
        throw new RuntimeException('Empty or negative timing series.');
    }
    $out = ['n' => $n, 'min' => $values[0], 'max' => $values[$n - 1], 'sum' => round(array_sum($values), 4)];
    foreach ([50, 95, 99] as $p) {
        if ($p === 50 || $n >= 100) {
            $out["p$p"] = $values[(int) ceil($n * $p / 100) - 1];
        }
    }

    return $out;
}
function median(array $values): float
{
    sort($values, SORT_NUMERIC);

    return ($values[intdiv(count($values) - 1, 2)] + $values[intdiv(count($values), 2)]) / 2;
}
foreach ([100, 1000] as $n) {
    $core = readResult("core-$n")['results'];
    if ($core['verified_rows'] !== $n + 2000 || $core['tenants'] !== $n) {
        throw new RuntimeException('Incorrect core dataset');
    }
    $report['core'][$n] = ['sizes' => $core['sizes'], 'timings' => array_map('stats', $core['samples_ms'])];
}
$report['scope'] = array_map('stats', readResult('scope')['results']['samples_ms']);
foreach (readResult('lifecycle')['results']['datasets'] as $data) {
    $sizes = $data['sizes'];
    $report['lifecycle'][$data['target_mib']] = [
        'timings' => array_map('stats', $data['samples_ms']),
        'source_bytes' => $sizes[0]['source_bytes'],
        'snapshot_bytes' => $sizes[0]['snapshot_bytes'],
        'median_zip_bytes' => median(array_column($sizes, 'zip_bytes')),
        'median_export_bytes' => median(array_column($sizes, 'export_bytes')),
        'verified_round_trips' => $data['verified_round_trips'],
    ];
}
$jobs = readResult('jobs')['results'];
$worker = $jobs['worker'];
$report['jobs'] = stats($worker['latency_ms']) + [
    'first100' => stats(array_slice($worker['latency_ms'], 0, 100)),
    'last100' => stats(array_slice($worker['latency_ms'], -100)),
    'heap_before' => $worker['php_heap'][0],
    'heap_end' => end($worker['php_heap']),
    'post_gc' => $worker['post_gc'],
    'peak_sampled_live' => max(array_column($worker['php_heap'], 'live_bytes')),
    'verified_rows' => $worker['verified_rows_a_b'],
];
$ai = $jobs['ai']['latency_ms'];
$report['ai'] = array_map('stats', $ai) + [
    'first20' => stats(array_slice($ai['growing_thread'], 0, 20)),
    'last20' => stats(array_slice($ai['growing_thread'], -20)),
    'verified' => $jobs['ai']['verified'],
];
foreach ([1, 4] as $w) {
    $trials = [];
    foreach (range(1, 4) as $i) {
        $trial = readResult("writers-$w-$i");
        if ($trial['workers'] !== $w || $trial['iterations_per_worker'] !== 2000) {
            throw new RuntimeException('Writer parameters differ');
        }
        foreach (['shared', 'independent'] as $mode) {
            $run = $trial[$mode];
            if ($w * 2000 !== $run['verified_rows'] + $run['lock_errors']) {
                throw new RuntimeException('Writer verification mismatch');
            }
            $trials[$mode][] = $run;
        }
    }
    foreach ($trials as $mode => $runs) {
        $summary = [];
        foreach (['writes_per_s', 'p50_ms', 'p95_ms', 'p99_ms', 'max_ms', 'start_skew_ms', 'all_workers_overlap_ms'] as $metric) {
            $values = array_column($runs, $metric);
            $summary[$metric] = ['median' => median($values), 'min' => min($values), 'max' => max($values)];
        }
        foreach (['verified_rows', 'lock_errors'] as $metric) {
            $summary[$metric] = array_sum(array_column($runs, $metric));
        }
        $report['writers'][$w][$mode] = $summary;
    }
}
echo json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT).PHP_EOL;
