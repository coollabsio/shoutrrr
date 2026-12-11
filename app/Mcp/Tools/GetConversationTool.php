<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Schemas\MessageOutputSchema;
use App\Mcp\Tools\Concerns\HandlesMessageActions;
use App\Mcp\Tools\Concerns\RequiresMessages;
use App\Mcp\Tools\Concerns\WorkspaceTool;
use App\Models\Conversation;
use App\Services\Messaging\ConversationResponses;
use App\Support\ConversationView;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('Get one direct-message conversation and a page of its messages, oldest first within the page; pass next_cursor as cursor for older messages. Reading does not mark the conversation read; use mark_conversation_read.')]
#[IsReadOnly]
class GetConversationTool extends WorkspaceTool
{
    use HandlesMessageActions;
    use RequiresMessages;

    public function handle(Request $request, ConversationResponses $responses): Response|ResponseFactory
    {
        if ($this->bindWorkspace($request) === null) {
            return Response::error(self::NOT_BOUND);
        }

        $validated = $request->validate([
            'conversation_id' => ['required', 'string'],
            ...ConversationResponses::pageRules(),
        ]);
        $conversation = $this->findConversation($request);

        if (! $conversation instanceof Conversation) {
            return Response::error(self::CONVERSATION_NOT_FOUND);
        }

        $page = $responses->messages($conversation, $validated);

        return Response::structured([
            'conversation' => ConversationView::make($conversation),
            'messages' => $page['data'],
            'next_cursor' => $page['next_cursor'],
            'has_more' => $page['has_more'],
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'conversation_id' => MessageOutputSchema::conversationId($schema),
            'limit' => $schema->integer()->description('Messages per page (1-100, default 25).'),
            'cursor' => $schema->string()->description('next_cursor from the previous call, for older messages. Omit for the latest page.'),
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'conversation' => MessageOutputSchema::conversation($schema)->required(),
            'messages' => $schema->array()->items(MessageOutputSchema::message($schema))->required(),
            'next_cursor' => $schema->string()->nullable()->description('Pass as cursor for older messages; null when there are none.'),
            'has_more' => $schema->boolean()->required(),
        ];
    }
}
