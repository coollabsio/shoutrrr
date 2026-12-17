<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\WorkspaceTool;
use App\Models\Conversation;
use App\Services\Messaging\MessagingInbox;
use App\Support\ConversationListItem;
use App\Support\InstanceSettings;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;

#[Description('Private message (DM) conversations, most recent first, 30 per page. Pass conversation_id to read its messages instead. Reply, mark read or archive with manage-conversation-tool.')]
class ListConversationsTool extends WorkspaceTool
{
    public function shouldRegister(InstanceSettings $settings): bool
    {
        return $settings->messagesEnabled();
    }

    public function handle(Request $request, MessagingInbox $inbox): Response
    {
        $workspaceId = $this->bindWorkspace($request);
        if ($workspaceId === null) {
            return Response::error('This connection is not bound to a workspace. Reconnect and select a workspace.');
        }

        $validated = $request->validate([
            'conversation_id' => ['nullable', 'string'],
            'archived' => ['boolean'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        if (($validated['conversation_id'] ?? null) !== null) {
            $conversation = Conversation::query()->whereKey($validated['conversation_id'])->first();

            return $conversation === null
                ? Response::error('No conversation with that id exists in this workspace.')
                : $this->json($inbox->thread($conversation));
        }

        $page = $inbox->conversations($workspaceId, (bool) ($validated['archived'] ?? false))
            ->paginate(30, ['*'], 'page', (int) ($validated['page'] ?? 1));

        return $this->json([
            'conversations' => $page->getCollection()->map(fn (Conversation $c): array => ConversationListItem::make($c))->all(),
            'page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'total' => $page->total(),
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'conversation_id' => $schema->string()->description('Read this conversation\'s messages, oldest first.'),
            'archived' => $schema->boolean()->description('Show archived conversations instead of the inbox.'),
            'page' => $schema->integer()->min(1)->description('Page number, default 1.'),
        ];
    }
}
