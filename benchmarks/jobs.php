<?php

declare(strict_types=1);

namespace TenantBenchmarks;

use App\Models\User;
use Example\Ai\ResearchAssistant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\DB;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Promptable;
use NexusScholar\LaravelTenantSqlite\Facades\TenantDatabase;
use NexusScholar\LaravelTenantSqlite\Queue\Middleware\ActivateTenantForJob;
use RuntimeException;

require_once dirname(__DIR__).'/examples/ai/ResearchAssistant.php';

final readonly class InsertBenchmarkNote implements ShouldQueue
{
    public function __construct(public string $tenantKey, public int $index) {}

    public function middleware(): array
    {
        return [new ActivateTenantForJob];
    }

    public function handle(): void
    {
        DB::connection('tenant')->table('notes')->insert(['name' => $this->tenantKey.':'.$this->index]);
    }
}

final class StatelessAssistant implements Agent
{
    use Promptable;

    public function instructions(): string
    {
        return (new ResearchAssistant)->instructions();
    }
}

return static function (int $iterations): array {
    $check = static function (bool $ok, string $reason): void {
        if (! $ok) {
            throw new RuntimeException($reason);
        }
    };
    $check($iterations > 0 && config('ai.conversations.connection') === 'tenant', 'Expected positive iterations and AI tenant storage');
    $queue = app('queue')->connection('database');
    $worker = app('queue.worker');
    $options = new WorkerOptions(sleep: 0, maxTries: 1);
    $prefix = 'bench-'.bin2hex(random_bytes(6));
    $keys = [$prefix.'-a', $prefix.'-b'];
    $modes = ['stateless', 'new_conversation', 'growing_thread'];
    foreach ([...$keys, ...array_map(fn ($mode) => $prefix.'-'.$mode, $modes), $prefix.'-warm'] as $key) {
        TenantDatabase::provision($key);
        TenantDatabase::migrate($key);
    }

    $checkCleanup = static function () use ($check): void {
        $check(TenantDatabase::current() === null && ! config()->has('database.connections.tenant')
            && ! isset(DB::getConnections()['tenant']), 'Tenant state survived job or prompt');
    };
    $insert = static function (string $key, int $i) use ($prefix, $queue, $worker, $options, $checkCleanup): float {
        $queue->push(new InsertBenchmarkNote($key, $i), '', $prefix);
        $start = hrtime(true);
        $worker->runNextJob('database', $prefix, $options);
        $ms = (hrtime(true) - $start) / 1e6;
        $checkCleanup();

        return $ms;
    };
    $insert($prefix.'-warm', -1);
    $check(DB::connection()->table('failed_jobs')->where('queue', $prefix)->doesntExist(), 'Worker warmup failed');

    // Preallocate timing and memory buffers so their growth does not dominate the worker trend.
    $samples = array_fill(0, $iterations, 0.0);
    $interval = max(1, (int) ceil($iterations / 20));
    $memory = [];
    for ($i = 0; $i < $iterations; $i += $interval) {
        $memory[$i] = ['jobs' => $i, 'live_bytes' => 0, 'allocated_bytes' => 0];
    }
    $memory[$iterations] = ['jobs' => $iterations, 'live_bytes' => 0, 'allocated_bytes' => 0];
    $capture = static function (int $i) use (&$memory): void {
        $memory[$i]['live_bytes'] = memory_get_usage();
        $memory[$i]['allocated_bytes'] = memory_get_usage(true);
    };
    gc_collect_cycles();
    $capture(0);
    for ($i = 0; $i < $iterations; $i++) {
        $samples[$i] = $insert($keys[$i % 2], $i);
        if (isset($memory[$i + 1])) {
            $capture($i + 1);
        }
    }
    gc_collect_cycles();
    $postGc = ['live_bytes' => memory_get_usage(), 'allocated_bytes' => memory_get_usage(true)];
    $check($queue->size($prefix) === 0 && DB::table('failed_jobs')->where('queue', $prefix)->doesntExist(), 'Missing or failed queue jobs');
    $counts = [];
    foreach ($keys as $parity => $key) {
        $names = TenantDatabase::run($key, fn () => DB::connection('tenant')->table('notes')->orderBy('id')->pluck('name')->all());
        $expected = [];
        for ($i = $parity; $i < $iterations; $i += 2) {
            $expected[] = $key.':'.$i;
        }
        $check($names === $expected, 'Incorrect tenant rows after queue run');
        $counts[] = count($names);
    }

    $userId = DB::table('users')->insertGetId(['name' => 'Benchmark', 'email' => $prefix.'@example.test', 'password' => 'unused']);
    $reply = 'Synthetic response for a local benchmark.';
    $prompt = 'Summarize the synthetic study of eight plots.';
    $fake = static fn () => $reply;
    ResearchAssistant::fake($fake);
    StatelessAssistant::fake($fake);
    $ask = static function (string $mode, string $key, ?string $id) use ($prompt, $userId) {
        if ($mode === 'stateless') {
            // Match the central participant lookup and tenant scope used by ResearchAssistant::ask.
            User::query()->findOrFail($userId);

            return TenantDatabase::run($key, fn () => (new StatelessAssistant)->prompt($prompt));
        }

        return ResearchAssistant::ask($key, $userId, $prompt, $id);
    };
    $warmId = null;
    foreach ($modes as $mode) {
        $warmId = $ask($mode, $prefix.'-warm', $warmId)->conversationId;
    }
    $n = min(100, $iterations);
    $latencies = array_fill_keys($modes, []);
    $thread = null;
    for ($i = 0; $i < $n; $i++) {
        // Rotate the first mode each round to spread cache and scheduling effects.
        for ($j = 0; $j < 3; $j++) {
            $mode = $modes[($i + $j) % 3];
            $id = $mode === 'growing_thread' ? $thread : null;
            $start = hrtime(true);
            $response = $ask($mode, $prefix.'-'.$mode, $id);
            $latencies[$mode][] = (hrtime(true) - $start) / 1e6;
            $check($response->text === $reply, 'Unexpected SDK response');
            if ($mode === 'growing_thread') {
                $thread = $response->conversationId;
                $check(filled($thread) && ($id === null || $id === $thread), 'Unexpected thread change');
            }
            $checkCleanup();
        }
    }
    $stored = [];
    foreach ($modes as $mode) {
        $stored[$mode] = TenantDatabase::run($prefix.'-'.$mode, static function () {
            $db = DB::connection('tenant');

            return [
                'conversations' => $db->table('agent_conversations')->count(),
                'completed_messages' => $db->table('agent_conversation_messages')->where('status', 'completed')->count(),
            ];
        });
        $check($stored[$mode]['conversations'] === match ($mode) {
            'stateless' => 0,
            'new_conversation' => $n,
            'growing_thread' => 1,
        } && $stored[$mode]['completed_messages'] === ($mode === 'stateless' ? 0 : 2 * $n), 'Unexpected persisted conversation totals');
    }

    return [
        'worker' => [
            'operation' => 'Database Worker::runNextJob including tenant middleware, one note insert and acknowledgement. Push excluded.',
            'warmup_jobs' => 1,
            'samples' => $iterations,
            'latency_ms' => $samples,
            'verified_rows_a_b' => $counts,
            'php_heap' => array_values($memory),
            'post_gc' => $postGc,
        ],
        'ai' => [
            'operation' => 'SDK fake with fixed text, central user lookup and tenant scope per call. Rotating order. Growing thread starts at turn one.',
            'samples_per_mode' => $n,
            'warmup_per_mode' => 1,
            'latency_ms' => $latencies,
            'verified' => $stored,
        ],
    ];
};
