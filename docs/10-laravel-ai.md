# Laravel AI conversations in tenant SQLite files

[ResearchAssistant](../examples/ai/ResearchAssistant.php) is a host application example. It uses the Laravel AI SDK's conversation store with a stable connection name. The tenancy package switches the SQLite file behind that name. Accounts and the database queue remain central. Neither the package runtime nor its normal test suite requires Laravel AI.

## Run the disposable examples

From the package checkout with PHP 8.5, Composer, PDO SQLite and ZIP, run either command. Composer needs network access to install the temporary application. No model provider credentials are needed. Each command prints the temporary application directory and leaves it available for inspection.

~~~sh
php tests/Consumer/smoke.php 12 --ai
php tests/Consumer/smoke.php 13 --ai
~~~

Omit `--ai` for a normal consumer without the SDK. The AI checks use synthetic study descriptions and `ResearchAssistant::fake()`. The SDK, database store, Laravel migrations, queue serialization, worker and SQLite recovery operations are real. The fake replaces model generation. No answer quality or live provider behavior is evaluated.

## Add the example to a host application

1. In the application, install `laravel/ai` with `composer require "laravel/ai:^1.7"`. Let Composer check compatibility with your actual framework and dependencies. The example was developed with SDK 1.7.0. Keep the tenancy package's central registry migration in the normal application migrations.
2. Copy the [assistant class](../examples/ai/ResearchAssistant.php) to `app/Ai/ResearchAssistant.php`. Change its namespace to `App\Ai`. Use a stable class name across deployments because the SDK stores the agent identity. The example expects the host's central `App\Models\User` with integer IDs. Adapt that lookup if your participants differ.
3. In the application's `config/ai.php`, set the nested conversation connection. Preserve the SDK's other options. Copy its configuration from `vendor/laravel/ai/config/ai.php` first if needed. Use the name configured in `tenant-database.connection_name`.

~~~php
'conversations' => [
    'connection' => 'tenant',
],
~~~

4. For a new setup, place the SDK conversation migration from `vendor/laravel/ai/database/migrations` in `database/migrations/tenant` only. Do not leave another copy at the top level. The [disposable installer](../tests/Consumer/ai/install.php) demonstrates the layout. Review SDK migrations individually on upgrades. Changing configuration does not transfer central histories already stored in an existing application.
5. Rebuild the configuration cache and restart workers before resolving the SDK conversation store. The store captures the connection name when it is first created. Keep the name fixed across requests. Migrate each intended tenant using the normal tenant migration workflow. Check that `agent_conversations` and `agent_conversation_messages` appear in its file and that new installations did not create those tables centrally.

## Prompt and continue

This example assumes the application has already checked the signed-in user's workspace membership, derived the key from that workspace and approved the material for processing. For a local demonstration, register the fake before invoking the assistant.

~~~php
use App\Ai\ResearchAssistant;

ResearchAssistant::fake(fn (string $prompt) => 'Synthetic response to '.$prompt);

$first = ResearchAssistant::ask(
    $workspaceKey,
    $user->getKey(),
    'Summarize this study design: 24 plots were randomly assigned to two treatments.'
);

$next = ResearchAssistant::ask(
    $workspaceKey,
    $user->getKey(),
    'Which limitations cannot be assessed from this description?',
    $first->conversationId,
);
~~~

Each call loads the central participant, enters the workspace, checks the configured storage connection and creates a new agent instance. Continuation additionally checks ownership through the SDK inside that workspace. Keep both the workspace key and conversation ID in application references. A copied workspace can legitimately contain the same conversation ID. Checking conversation ownership alone does not establish workspace membership.

## Worker and failure behavior

The [queue check](../tests/Consumer/ai/worker.php) sends three serialized application jobs through a database queue in A/B/A order. The worker invokes the synchronous assistant inside the job. For production, recheck workspace membership when executing a job and prefer identifiers over sensitive prompt text in queue payloads. A scope around dispatch alone ends before the worker executes. Do not hold a SQLite write transaction open across a provider call.

The [conversation checks](../tests/Consumer/ai/check.php) run migrations twice, reject an incorrect connection and wrong-workspace or wrong-participant continuation, and simulate a provider exception inside an outer tenant scope. The next prompt in the outer workspace must see only its own history. This checks cleanup. It does not promise that a failed SDK call leaves no message records or that retries are idempotent.

## Transfer and restore

The [portability check](../tests/Consumer/ai/portability.php) stores a note and an AI exchange, exports the file and imports it into another workspace. It reads the original messages through the SDK, continues the imported thread and checks that the source has not changed. It then archives the source, restores its export and continues the restored thread independently.

Follow the [recovery guide](09-workspace-recovery.md) for offline maintenance. The test uses the same central participant in both workspaces. A transfer to a different application requires explicit reconciliation of participant IDs, model types, agent classes and permissions before making history available. The ZIP contains local database records, including prompt and answer content. It does not include external attachments, provider-side history, credentials or remote vector indexes. Apply the workspace's retention and access rules to exports and rollback copies.

## Phase 4 validation

Local Windows runs with PHP 8.5.13 and SDK 1.7.0 passed both fresh consumer commands on Laravel 12.78.0 and 13.50.0. The applications used cached configuration. Each ran a separate database worker, participant and failure checks, and the export/import/restore scenario. Direct SQLite inspection in the development consumers showed zero central conversation tables and two completed exchanges in job-alpha versus one in job-beta.

The SDK-free consumer checks also passed in existing applications on Laravel 12.78.0 and 13.49.0. The separate core suite passed 64 tests and 350 assertions per combination on Laravel 12.78.0 with PHP 8.3–8.5 and Laravel 13.49.0 with PHP 8.3–8.6. These core counts exclude the AI checks. CI runs the optional SDK workflow on PHP 8.5 for each Laravel major. Hosted CI, streaming responses, parallel tenant scopes and live model calls were outside the local verification.
