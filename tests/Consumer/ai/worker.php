<?php

declare(strict_types=1);

use Example\Ai\ResearchAssistant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\DB;
use NexusScholar\LaravelTenantSqlite\Facades\TenantDatabase;

final readonly class AskResearchQuestion implements ShouldQueue
{
    public function __construct(
        public string $tenantKey,
        public int $userId,
        public string $prompt,
        public ?string $conversationId,
    ) {}

    public function handle(): void
    {
        ResearchAssistant::ask($this->tenantKey, $this->userId, $this->prompt, $this->conversationId);
    }
}

(function () use ($app): void {
    $queue = $app['queue']->connection('database');
    $worker = $app['queue.worker'];
    $options = new WorkerOptions(sleep: 0, maxTries: 1);
    $name = 'tenant-ai-'.bin2hex(random_bytes(5));
    $history = ['job-alpha' => [], 'job-beta' => []];
    $ids = [];

    foreach (array_keys($history) as $key) {
        TenantDatabase::provision($key);
        TenantDatabase::migrate($key);
    }

    foreach (['job-alpha', 'job-beta', 'job-alpha'] as $turn => $key) {
        $prompt = "Question {$turn} for {$key}";
        $job = new AskResearchQuestion($key, 1, $prompt, $ids[$key] ?? null);
        $queue->push($job, '', $name);
        verifyConsumer($queue->size($name) === 1, 'Expected one serialized AI job');
        $worker->runNextJob('database', $name, $options);
        verifyConsumer($queue->size($name) === 0, 'Worker did not consume the AI job');
        verifyConsumer(! DB::table('failed_jobs')->where('queue', $name)->exists(), 'AI job failed');
        verifyConsumer(TenantDatabase::current() === null, 'AI job retained a tenant');
        verifyConsumer(! config()->has('database.connections.tenant'), 'AI job retained tenant configuration');
        verifyConsumer(! isset(DB::getConnections()['tenant']), 'AI job retained an open connection');

        $history[$key][] = $prompt;
        $ids[$key] = TenantDatabase::run($key, function () use ($key, $history, $ids): string {
            $db = DB::connection('tenant');
            $conversation = $db->table('agent_conversations')->sole();
            verifyConsumer((int) $conversation->participant_id === 1, 'Unexpected conversation participant');
            verifyConsumer(! isset($ids[$key]) || $ids[$key] === $conversation->id, 'Worker switched conversations');
            $messages = $db->table('agent_conversation_messages')->orderBy('id')->get();
            verifyConsumer($messages->pluck('conversation_id')->unique()->all() === [$conversation->id], 'Unexpected conversation in job history');
            verifyConsumer($messages->where('role', 'user')->pluck('content')->all() === $history[$key], 'Incorrect queued prompts');
            verifyConsumer($messages->where('role', 'assistant')->where('status', 'completed')->count() === count($history[$key]), 'Missing completed assistant response');

            return $conversation->id;
        });
    }

    verifyConsumer($ids['job-alpha'] !== $ids['job-beta'], 'Worker reused the same conversation across tenants');
    echo 'Queued AI prompts A/B/A passed'.PHP_EOL;
})();
