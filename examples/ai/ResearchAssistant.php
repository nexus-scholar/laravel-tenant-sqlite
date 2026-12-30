<?php

declare(strict_types=1);

namespace Example\Ai;

use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Laravel\Ai\Concerns\RemembersConversations;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\Conversational;
use Laravel\Ai\Contracts\ConversationStore;
use Laravel\Ai\Contracts\VerifiesConversationOwnership;
use Laravel\Ai\Models\Conversation;
use Laravel\Ai\Promptable;
use Laravel\Ai\Responses\AgentResponse;
use LogicException;
use NexusScholar\LaravelTenantSqlite\Facades\TenantDatabase;

final class ResearchAssistant implements Agent, Conversational
{
    use Promptable, RemembersConversations;

    public function instructions(): string
    {
        return 'Summarize the research material supplied in this conversation. Identify the study design, findings and limitations. Distinguish reported results from inference. Never invent citations or measurements.';
    }

    /**
     * Call only after the application has authorized this user's access to the workspace.
     */
    public static function ask(string $tenantKey, int $userId, string $prompt, ?string $conversationId = null): AgentResponse
    {
        $user = User::query()->findOrFail($userId);

        return TenantDatabase::run($tenantKey, static function () use ($user, $prompt, $conversationId): AgentResponse {
            if (config('ai.conversations.connection') !== TenantDatabase::current()->connectionName) {
                throw new LogicException('Configure Laravel AI to use the tenant connection.');
            }

            if ($conversationId !== null) {
                $store = app(ConversationStore::class);
                if (! $store instanceof VerifiesConversationOwnership || ! $store->conversationBelongsTo(
                    $conversationId,
                    Conversation::participantType($user),
                    Conversation::participantKey($user),
                )) {
                    throw new AuthorizationException('Conversation unavailable for this workspace and participant.');
                }
            }

            return (new self)->continueOrStart($conversationId, as: $user)->prompt($prompt);
        });
    }
}
