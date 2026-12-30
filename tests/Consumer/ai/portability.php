<?php

declare(strict_types=1);

use Example\Ai\ResearchAssistant;
use Illuminate\Support\Facades\DB;
use Laravel\Ai\Contracts\ConversationStore;
use NexusScholar\LaravelTenantSqlite\Facades\TenantDatabase;

(function (): void {
    $source = 'source-ai';
    $copy = 'copy-ai';
    TenantDatabase::provision($source);
    TenantDatabase::migrate($source);
    TenantDatabase::run($source, fn () => DB::connection('tenant')->table('notes')->insert(['name' => 'Study A']));

    $question = 'Which study used a control group?';
    $first = ResearchAssistant::ask($source, 1, $question);
    $id = $first->conversationId;
    verifyConsumer(filled($id) && filled($first->text), 'Missing source conversation ID or reply');

    // Read through the SDK so a raw copy of rows alone cannot satisfy the check.
    $check = static function (string $key, string $note, array $expected) use ($id): void {
        TenantDatabase::run($key, function () use ($key, $note, $expected, $id): void {
            $db = DB::connection('tenant');
            verifyConsumer($db->table('notes')->sole()->name === $note, "Unexpected study note in {$key}");
            verifyConsumer($db->table('agent_conversations')->sole()->id === $id, "Unexpected conversation in {$key}");
            $messages = app(ConversationStore::class)->getLatestConversationMessages($id, 100);
            verifyConsumer($messages->pluck('content')->all() === $expected, "Incorrect SDK history in {$key}");
        });
    };

    $original = [$question, $first->text];
    $check($source, 'Study A', $original);
    $export = TenantDatabase::export($source);
    verifyConsumer(TenantDatabase::verify($export->path)->sha256 === $export->sha256, 'AI export verification failed');
    TenantDatabase::import($copy, $export->path);
    $check($copy, 'Study A', $original);

    $copyQuestion = 'What was the comparison group?';
    $branch = ResearchAssistant::ask($copy, 1, $copyQuestion, $id);
    verifyConsumer($branch->conversationId === $id, 'Import continuation started a new conversation');
    TenantDatabase::run($copy, fn () => DB::connection('tenant')->table('notes')->update(['name' => 'Copy only']));
    $copyHistory = [...$original, $copyQuestion, $branch->text];
    $check($copy, 'Copy only', $copyHistory);
    $check($source, 'Study A', $original);

    // Archive the original file so the restore must reconstruct both notes and SDK history.
    TenantDatabase::archive($source);
    verifyConsumer(! TenantDatabase::exists($source), 'Source was not archived');
    TenantDatabase::restore($source, $export->path, force: true);
    $check($source, 'Study A', $original);
    $sourceQuestion = 'What was the primary outcome?';
    $restored = ResearchAssistant::ask($source, 1, $sourceQuestion, $id);
    verifyConsumer($restored->conversationId === $id, 'Restored continuation started a new conversation');
    $check($source, 'Study A', [...$original, $sourceQuestion, $restored->text]);
    $check($copy, 'Copy only', $copyHistory);
    verifyConsumer(TenantDatabase::current() === null, 'AI transfer left an active tenant');
    echo 'AI export, independent import, restore and SDK continuation passed'.PHP_EOL;
})();
