<?php

declare(strict_types=1);

// Storage-only control: one independent PDO connection and one autocommit insert per operation.
function writerConnection(string $file): PDO
{
    $db = new PDO('sqlite:'.$file);
    $db->exec('PRAGMA busy_timeout=5000');
    $db->exec('PRAGMA synchronous=NORMAL');
    $db->exec('PRAGMA foreign_keys=ON');
    $db->exec('PRAGMA wal_autocheckpoint=1000');
    if ($db->query('PRAGMA journal_mode')->fetchColumn() !== 'wal'
        || $db->query('PRAGMA synchronous')->fetchColumn() !== 1
        || $db->query('PRAGMA busy_timeout')->fetchColumn() !== 5000) {
        throw new RuntimeException('Unexpected SQLite settings.');
    }

    return $db;
}

function writerProcess(): void
{
    [$file, $id, $iterations, $ready] = json_decode(trim((string) fgets(STDIN)), true, flags: JSON_THROW_ON_ERROR);
    $db = writerConnection($file);
    $stmt = $db->prepare('INSERT INTO samples (writer, seq, payload) VALUES (?, ?, ?)');
    $payload = str_repeat('x', 256);
    $latencies = $busy = [];
    touch($ready);
    $start = (int) fgets(STDIN);
    if ($start <= 0) {
        throw new RuntimeException('Missing start barrier.');
    }
    while (($left = $start - hrtime(true)) > 0) {
        usleep((int) ceil($left / 1000));
    }
    $first = hrtime(true);
    for ($i = 0; $i < $iterations; $i++) {
        $before = hrtime(true);
        try {
            $stmt->execute([$id, $i, $payload]);
            $latencies[] = (hrtime(true) - $before) / 1000000;
        } catch (PDOException $e) {
            $code = (int) ($e->errorInfo[1] ?? 0) & 255;
            if (! in_array($code, [5, 6], true)) {
                throw $e;
            }
            $busy[] = ['seq' => $i, 'code' => $code, 'ms' => (hrtime(true) - $before) / 1000000];
            $stmt->closeCursor();
        }
    }
    $end = hrtime(true);
    echo json_encode(['id' => $id, 'offset_ns' => $first - $start, 'end_ns' => $end - $start,
        'latencies_ms' => $latencies, 'lock_errors' => $busy], JSON_THROW_ON_ERROR);
}

function contentionCase(string $dir, string $mode, int $workers, int $iterations): array
{
    $prefix = $dir.DIRECTORY_SEPARATOR.$mode;
    $processes = $inputs = $files = $results = $samples = [];
    $busy = 0;
    try {
        for ($i = 0; $i < ($mode === 'shared' ? 1 : $workers); $i++) {
            $files[$i] = $prefix.'-'.$i.'.sqlite';
            $db = new PDO('sqlite:'.$files[$i]);
            $db->exec('PRAGMA journal_mode=WAL');
            $db->exec('CREATE TABLE samples (writer INTEGER, seq INTEGER, payload TEXT, UNIQUE(writer,seq))');
            unset($db);
        }
        for ($id = 0; $id < $workers; $id++) {
            $base = $prefix.'-'.$id;
            $child = proc_open([PHP_BINARY, __FILE__, '--writer'], [
                ['pipe', 'r'], ['file', $base.'.json', 'w'], ['file', $base.'.err', 'w'],
            ], $pipes);
            if (! is_resource($child)) {
                throw new RuntimeException('Could not launch writer.');
            }
            $processes[$id] = $child;
            $inputs[$id] = $pipes[0];
            fwrite($inputs[$id], json_encode([$files[$id] ?? $files[0], $id, $iterations, $base.'.ready'], JSON_THROW_ON_ERROR)."\n");
        }
        $deadline = hrtime(true) + 60_000_000_000;
        foreach ($processes as $id => $child) {
            while (! is_file($prefix.'-'.$id.'.ready')) {
                if (hrtime(true) > $deadline || ! proc_get_status($child)['running']) {
                    throw new RuntimeException('Writer failed before barrier: '.file_get_contents($prefix.'-'.$id.'.err'));
                }
                usleep(1000);
            }
        }
        // Use a common monotonic deadline. Process creation and output serialization are outside timing.
        $start = hrtime(true) + 100_000_000;
        foreach ($inputs as $input) {
            fwrite($input, $start."\n");
            fclose($input);
        }
        foreach ($processes as $id => $child) {
            $status = proc_close($child);
            $base = $prefix.'-'.$id;
            if ($status !== 0) {
                throw new RuntimeException('Writer failed: '.file_get_contents($base.'.err'));
            }
            $result = json_decode(file_get_contents($base.'.json'), true, flags: JSON_THROW_ON_ERROR);
            $samples = array_merge($samples, $result['latencies_ms']);
            $busy += count($result['lock_errors']);
            $results[$id] = $result;
        }
        $verified = 0;
        foreach ($files as $index => $file) {
            $db = writerConnection($file);
            $counts = $db->query('SELECT writer, COUNT(*) FROM samples GROUP BY writer')->fetchAll(PDO::FETCH_KEY_PAIR);
            foreach ($results as $id => $result) {
                $expected = ($mode === 'shared' || $id === $index) ? count($result['latencies_ms']) : 0;
                if (($counts[$id] ?? 0) !== $expected) {
                    throw new RuntimeException('Unexpected row count or writer in SQLite file.');
                }
            }
            $verified += array_sum($counts);
            unset($db);
        }
        if ($verified + $busy !== $workers * $iterations || ! $verified) {
            throw new RuntimeException('Missing operations or no successful writes.');
        }
        $starts = array_column($results, 'offset_ns');
        $ends = array_column($results, 'end_ns');
        $seconds = (max($ends) - min($starts)) / 1e9;
        sort($samples);
        $pct = static fn (int $p): float => $samples[(int) ceil(count($samples) * $p / 100) - 1];

        return [
            'files' => count($files), 'verified_rows' => $verified, 'lock_errors' => $busy,
            'elapsed_s' => $seconds, 'writes_per_s' => $verified / $seconds,
            'start_skew_ms' => (max($starts) - min($starts)) / 1e6,
            'all_workers_overlap_ms' => max(0, min($ends) - max($starts)) / 1e6,
            'p50_ms' => $pct(50), 'p95_ms' => $pct(95), 'p99_ms' => $pct(99),
            'max_ms' => max($samples), 'writers' => $results,
        ];
    } finally {
        foreach ($inputs as $input) {
            if (is_resource($input)) {
                fclose($input);
            }
        }
        foreach ($processes as $child) {
            if (is_resource($child)) {
                proc_terminate($child);
                proc_close($child);
            }
        }
    }
}

if (($argv[1] ?? null) === '--writer') {
    writerProcess();
    exit(0);
}

$options = getopt('', ['workers:', 'iterations:', 'independent-first']);
$workers = filter_var($options['workers'] ?? 4, FILTER_VALIDATE_INT);
$iterations = filter_var($options['iterations'] ?? 500, FILTER_VALIDATE_INT);
if ($workers < 1 || $iterations < 1) {
    throw new InvalidArgumentException('Workers and iterations must be positive integers.');
}
$dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'tenant-writers-'.bin2hex(random_bytes(12));
if (! mkdir($dir, 0700)) {
    throw new RuntimeException('Unable to create temporary directory.');
}
try {
    $report = [
        'utc' => gmdate(DATE_ATOM), 'php' => PHP_VERSION, 'os' => PHP_OS_FAMILY,
        'sqlite' => (new PDO('sqlite::memory:'))->query('SELECT sqlite_version()')->fetchColumn(),
        'workers' => $workers, 'iterations_per_worker' => $iterations, 'payload_bytes' => 256,
        'settings' => ['journal_mode' => 'WAL', 'synchronous' => 'NORMAL', 'busy_timeout_ms' => 5000, 'wal_autocheckpoint' => 1000],
        'measurement' => 'PDO autocommit INSERT, prepared once per worker, no Laravel, no retry after busy timeout. Nearest-rank successful-write percentiles.',
    ];
    $order = isset($options['independent-first']) ? ['independent', 'shared'] : ['shared', 'independent'];
    foreach ($order as $mode) {
        $report[$mode] = contentionCase($dir, $mode, $workers, $iterations);
    }
    echo json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT).PHP_EOL;
} finally {
    foreach (new FilesystemIterator($dir) as $file) {
        unlink($file->getPathname());
    }
    rmdir($dir);
}
