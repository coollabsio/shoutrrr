<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Http\Requests\Engagement\RespondToReplyRequest;
use App\Mcp\Tools\Concerns\WorkspaceTool;
use App\Models\PostTargetReply;
use App\Services\Engagement\EngagementActionFailed;
use App\Services\Engagement\EngagementInbox;
use App\Support\InstanceSettings;
use App\Support\ReplyListItem;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

#[Description('Act on a reply from list-replies-tool: reply (publicly answer it, with text and/or media_ids from add-post-media-tool), like, unlike, delete (only replies we posted), mark_read or archive (the whole conversation). reply, like, unlike and delete are public on the platform and require confirm=true after the human approves.')]
class ManageReplyTool extends WorkspaceTool
{
    private const array CONSEQUENCES = [
        'reply' => 'This will publicly post a reply on the platform.',
        'like' => 'This will publicly like the reply on the platform.',
        'unlike' => 'This will remove the like on the platform.',
        'delete' => 'This will delete our reply from the platform.',
    ];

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
            'reply_id' => ['required', 'string'],
            'action' => ['required', 'in:reply,like,unlike,delete,mark_read,archive'],
            'text' => ['nullable', 'string'],
            'media_ids' => ['array'],
            'media_ids.*' => ['string'],
            'confirm' => ['boolean'],
        ]);
        $action = (string) $validated['action'];

        $reply = PostTargetReply::query()->whereKey($validated['reply_id'])->first();
        if ($reply === null) {
            return Response::error('No reply with that id exists in this workspace.');
        }

        if ($action === 'reply') {
            Validator::make(
                array_filter(['text' => $validated['text'] ?? null, 'media' => $validated['media_ids'] ?? null], fn (mixed $v): bool => $v !== null),
                RespondToReplyRequest::rulesFor($reply),
            )->validate();
        }

        if (isset(self::CONSEQUENCES[$action]) && $unconfirmed = $this->requireConfirmation($request, self::CONSEQUENCES[$action])) {
            return $unconfirmed;
        }

        try {
            if ($action === 'reply') {
                return $this->json(['reply' => ReplyListItem::make($inbox->respond($reply, (string) ($validated['text'] ?? ''), array_values($validated['media_ids'] ?? [])))]);
            }

            match ($action) {
                'like' => $inbox->like($reply),
                'unlike' => $inbox->unlike($reply),
                'delete' => $inbox->delete($reply),
                'mark_read' => $inbox->markRead($reply),
                default => $inbox->archive($reply),
            };
        } catch (EngagementActionFailed|HttpExceptionInterface $e) {
            return Response::error($e->getMessage());
        }

        return $this->json(['done' => $action]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'reply_id' => $schema->string()->description('Id of the reply (from list-replies-tool).')->required(),
            'action' => $schema->string()->enum(['reply', 'like', 'unlike', 'delete', 'mark_read', 'archive'])->required(),
            'text' => $schema->string()->description('For action=reply: the reply text, within the account\'s length limit.'),
            'media_ids' => $schema->array()->items($schema->string())->description('For action=reply: media ids from add-post-media-tool, on platforms that allow media in replies.'),
            'confirm' => $schema->boolean()->description('Must be true for reply, like, unlike and delete.'),
        ];
    }
}
