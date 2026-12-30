<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Example\Ai\ResearchAssistant;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Ai\Contracts\ConversationStore;
use NexusScholar\LaravelTenantSqlite\Facades\TenantDatabase;

require dirname(__DIR__, 3).'/examples/ai/ResearchAssistant.php';

verifyConsumer(config('ai.conversations.connection') === 'tenant', 'Missing tenant AI configuration');
foreach ([1, 2] as $id) {
    DB::table('users')->insert(['id' => $id, 'name' => "Researcher $id", 'email' => "researcher$id@example.test", 'password' => 'unused']);
}

$fake = static function (string $prompt): string {
    if ($prompt === 'simulate outage') {
        throw new RuntimeException('Simulated provider outage');
    }

    return "Synthetic reply: $prompt";
};
ResearchAssistant::fake($fake);
foreach (['research-a', 'research-b'] as $key) {
    TenantDatabase::provision($key);
    TenantDatabase::migrate($key);
    TenantDatabase::migrate($key);
    TenantDatabase::run($key, static function () {
        foreach (['agent_conversations', 'agent_conversation_messages'] as $table) {
            verifyConsumer(Schema::connection('tenant')->hasTable($table), "Missing tenant table $table");
        }
    });
}
config(['ai.conversations.connection' => 'sqlite']);
try {
    ResearchAssistant::ask('research-a', 1, 'Wrong connection');
    throw new RuntimeException('Unexpected prompt with central AI storage');
} catch (LogicException $e) {
    verifyConsumer($e->getMessage() === 'Configure Laravel AI to use the tenant connection.', 'Unexpected configuration error');
} finally {
    config(['ai.conversations.connection' => 'tenant']);
}
verifyConsumer(TenantDatabase::current() === null, 'Configuration failure left a tenant active');
$first = ResearchAssistant::ask('research-a', 1, 'Study A: eight participants');
$second = ResearchAssistant::ask('research-b', 1, 'Study B: three controls');
verifyConsumer(filled($first->conversationId) && filled($second->conversationId) && $first->conversationId !== $second->conversationId, 'Missing or reused conversation');
$next = ResearchAssistant::ask('research-a', 1, 'What is the sample size?', $first->conversationId);
verifyConsumer($next->conversationId === $first->conversationId, 'Conversation changed');
$history = static fn (string $key, string $id) => TenantDatabase::run($key, fn () => app(ConversationStore::class)->getLatestConversationMessages($id, 100)->pluck('content')->all());
verifyConsumer($history('research-a', $first->conversationId) === ['Study A: eight participants', $first->text, 'What is the sample size?', $next->text], 'Unexpected A history');
verifyConsumer($history('research-b', $second->conversationId) === ['Study B: three controls', $second->text], 'Unexpected B history');
foreach ([['research-b', 1], ['research-a', 2]] as [$key,$participant]) {
    try {
        ResearchAssistant::ask($key, $participant, 'wrong conversation', $first->conversationId);
        throw new RuntimeException('Unexpected continuation');
    } catch (AuthorizationException) {
        verifyConsumer(TenantDatabase::current() === null, 'Denied continuation retained scope');
    }
}
echo 'Tenant A/B/A conversations and participant checks passed'.PHP_EOL;

TenantDatabase::run('research-b', function () use ($first) {
    try {
        ResearchAssistant::ask('research-a', 1, 'simulate outage', $first->conversationId);
        throw new RuntimeException('Expected provider outage');
    } catch (RuntimeException $e) {
        verifyConsumer($e->getMessage() === 'Simulated provider outage', 'Unexpected SDK error: '.$e->getMessage());
    }
    verifyConsumer(TenantDatabase::current()?->tenantKey === 'research-b' && DB::connection('tenant')->getDatabaseName() === TenantDatabase::path('research-b'), 'Outage did not restore outer scope');
});
verifyConsumer(TenantDatabase::current() === null && ! config()->has('database.connections.tenant'), 'Provider failure left tenant connection');
$after = ResearchAssistant::ask('research-b', 1, 'Continue B', $second->conversationId);
verifyConsumer($history('research-b', $second->conversationId) === ['Study B: three controls', $second->text, 'Continue B', $after->text], 'Incorrect B history after outage');
echo 'Simulated provider outage and recovery passed'.PHP_EOL;
require __DIR__.'/worker.php';
require __DIR__.'/portability.php';
foreach (['agent_conversations', 'agent_conversation_messages'] as $table) {
    verifyConsumer(! Schema::hasTable($table), "Unexpected central table $table");
}
verifyConsumer(TenantDatabase::current() === null && ! config()->has('database.connections.tenant'), 'AI suite retained a tenant');
echo 'AI consumer passed on Laravel '.$app->version().' / SDK '.InstalledVersions::getPrettyVersion('laravel/ai').PHP_EOL;
