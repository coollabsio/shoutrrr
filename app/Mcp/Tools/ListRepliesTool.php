<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Enums\Platform;
use App\Mcp\Tools\Concerns\WorkspaceTool;
use App\Models\PostTargetReply;
use App\Services\Engagement\EngagementInbox;
use App\Support\InstanceSettings;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;

#[Description('The engagement inbox: replies and comments people left on published posts, newest conversation first, 25 per page. Pass reply_id to read that whole conversation instead (this marks it read). Act on replies with manage-reply-tool.')]
class ListRepliesTool extends WorkspaceTool
{
    public function shouldRegister(InstanceSettings $settings): bool
    {
        return $settings->engagementEnabled();
    }

    public function handle(Request $request, EngagementInbox $inbox): Response
    {
        if ($this->bindWorkspace($request) === null) {
            return Response::error('This connection is not bound to a workspace. Reconnect and select a workspace.');
        }

        $validated = $request->validate([
            'reply_id' => ['nullable', 'string'],
            'account_id' => ['nullable', 'string'],
            'platform' => ['nullable', Rule::enum(Platform::class)],
            'post_id' => ['nullable', 'string'],
            'unread' => ['boolean'],
            'archived' => ['boolean'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        if (($validated['reply_id'] ?? null) !== null) {
            $reply = PostTargetReply::query()->whereKey($validated['reply_id'])->first();

            return $reply === null
                ? Response::error('No reply with that id exists in this workspace.')
                : $this->json($inbox->thread($reply));
        }

        $page = $inbox->conversations($inbox->filter([
            'account' => (string) ($validated['account_id'] ?? ''),
            'platform' => (string) ($validated['platform'] ?? ''),
            'post' => (string) ($validated['post_id'] ?? ''),
            'unread' => (bool) ($validated['unread'] ?? false),
            'archived' => (bool) ($validated['archived'] ?? false),
        ]), (int) ($validated['page'] ?? 1));

        return $this->json([
            'conversations' => $page->items(),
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
            'reply_id' => $schema->string()->description('Read the full conversation this reply belongs to.'),
            'account_id' => $schema->string()->description('Only replies to this connected account.'),
            'platform' => $schema->string()->enum(array_column(Platform::cases(), 'value'))->description('Only this platform.'),
            'post_id' => $schema->string()->description('Only replies to this post.'),
            'unread' => $schema->boolean()->description('Only unread conversations.'),
            'archived' => $schema->boolean()->description('Show archived conversations instead of the inbox.'),
            'page' => $schema->integer()->min(1)->description('Page number, default 1.'),
        ];
    }
}
