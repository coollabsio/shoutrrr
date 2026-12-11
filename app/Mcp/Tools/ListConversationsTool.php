<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Schemas\MessageOutputSchema;
use App\Mcp\Tools\Concerns\HandlesMessageActions;
use App\Mcp\Tools\Concerns\RequiresMessages;
use App\Mcp\Tools\Concerns\WorkspaceTool;
use App\Services\Messaging\ConversationResponses;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('List direct-message conversations, latest message first. Archived conversations are left out unless archived=true. Pass an id to get_conversation or send_direct_message; can_reply_now is false once a reply window has closed.')]
#[IsReadOnly]
class ListConversationsTool extends WorkspaceTool
{
    use HandlesMessageActions;
    use RequiresMessages;

    public function handle(Request $request, ConversationResponses $responses): Response|ResponseFactory
    {
        if ($this->bindWorkspace($request) === null) {
            return Response::error(self::NOT_BOUND);
        }

        return Response::structured($responses->conversations($request->validate(ConversationResponses::listRules())));
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'archived' => $schema->boolean()->description('true to list only archived conversations. Default: conversations that are not archived.'),
            'account_id' => $schema->string()->description('Limit to one connected account id.'),
            'platform' => $schema->string()->description('Limit to one platform, e.g. x or instagram.'),
            'limit' => $schema->integer()->description('Conversations per page (1-100, default 25).'),
            'cursor' => $schema->string()->description('next_cursor from the previous page. Omit for the first page.'),
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'data' => $schema->array()->items(MessageOutputSchema::conversation($schema))->required(),
            'next_cursor' => $schema->string()->nullable()->description('Pass as cursor to fetch the next page; null on the last page.'),
            'has_more' => $schema->boolean()->required(),
        ];
    }
}
