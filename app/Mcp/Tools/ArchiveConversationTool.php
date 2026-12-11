<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Schemas\CommentOutputSchema;
use App\Mcp\Schemas\MessageOutputSchema;
use App\Mcp\Tools\Concerns\HandlesMessageActions;
use App\Mcp\Tools\Concerns\WorkspaceTool;
use App\Mcp\Tools\Concerns\WritesMessages;
use App\Models\Conversation;
use App\Services\Messaging\MessageActions;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Description('Archive a direct-message conversation; list_conversations then shows it only with archived=true. Safe to repeat.')]
#[IsIdempotent]
class ArchiveConversationTool extends WorkspaceTool
{
    use HandlesMessageActions;
    use WritesMessages;

    public function handle(Request $request, MessageActions $actions): Response|ResponseFactory
    {
        if ($this->bindWorkspace($request) === null) {
            return Response::error(self::NOT_BOUND);
        }

        if ($denied = $this->requireWriteAccess($request)) {
            return $denied;
        }

        return $this->idempotent($request, function () use ($request, $actions): array|Response {
            $request->validate(['conversation_id' => ['required', 'string']]);
            $conversation = $this->findConversation($request);

            if (! $conversation instanceof Conversation) {
                return Response::error(self::CONVERSATION_NOT_FOUND);
            }

            $actions->archive($conversation);

            return ['conversation_id' => $conversation->id, 'archived' => true];
        });
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'conversation_id' => MessageOutputSchema::conversationId($schema),
            'idempotency_key' => CommentOutputSchema::idempotencyKey($schema),
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'conversation_id' => $schema->string()->required(),
            'archived' => $schema->boolean()->required(),
        ];
    }
}
