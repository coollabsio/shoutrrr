<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Dto\Messaging\MessageActionResult;
use App\Mcp\Schemas\CommentOutputSchema;
use App\Mcp\Schemas\MessageOutputSchema;
use App\Mcp\Support\StoredToolError;
use App\Mcp\Tools\Concerns\HandlesMessageActions;
use App\Mcp\Tools\Concerns\WorkspaceTool;
use App\Mcp\Tools\Concerns\WritesMessages;
use App\Models\Conversation;
use App\Models\DirectMessage;
use App\Services\Messaging\ConversationResponses;
use App\Services\Messaging\MessageActions;
use App\Support\DirectMessageView;
use App\Support\ReplyMediaRules;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Description('Send a direct message in an existing conversation. Irreversible and outward-facing. Requires confirm=true. Instagram and Facebook only allow replies within 24 hours of the other person\'s last message (see can_reply_now); Bluesky DMs take no media. A failure that says it may have gone through must be checked with get_conversation before retrying with a new idempotency_key.')]
#[IsOpenWorld]
#[IsDestructive(false)]
class SendDirectMessageTool extends WorkspaceTool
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

        return $this->idempotent($request, function () use ($request, $actions): array|Response|StoredToolError {
            $conversation = $this->findConversation($request);

            if (! $conversation instanceof Conversation) {
                return Response::error(self::CONVERSATION_NOT_FOUND);
            }

            $validated = $request->validate([
                'conversation_id' => ['required', 'string'],
                'confirm' => ['boolean'],
                ...ConversationResponses::sendRules($conversation),
            ]);

            /** @var list<string> $mediaIds */
            $mediaIds = array_values($validated['media_ids'] ?? []);
            ReplyMediaRules::resolve($conversation->workspace_id, $conversation->platform, $mediaIds, ReplyMediaRules::KIND_DM, 'media_ids');

            // Refusals that need no platform request (a closed window
            // included) come before the confirmation, so a human is never
            // asked to approve a message that cannot be sent.
            if (($refusal = $actions->sendRefusal($conversation)) instanceof MessageActionResult) {
                return $this->failedSend($refusal);
            }

            $text = (string) ($validated['text'] ?? '');
            $handle = $conversation->account === null ? 'your account' : ltrim($conversation->account->handle, '@');
            $consequence = sprintf(
                'This will send a direct message as @%s on %s to @%s: "%s" with %d media.',
                $handle,
                $conversation->platform->label(),
                ltrim((string) $conversation->counterpart_handle, '@'),
                Str::limit($text, 80),
                count($mediaIds),
            );

            // Returned as an error Response, which releases the key: the
            // confirmed call can reuse it.
            if ($unconfirmed = $this->requireConfirmation($request, $consequence)) {
                return $unconfirmed;
            }

            $result = $actions->send($conversation, $text, $mediaIds);

            if (! $result->isOk() || ! $result->row instanceof DirectMessage) {
                return $this->failedSend($result);
            }

            return [
                'status' => 'sent',
                'message' => DirectMessageView::make($result->row),
            ];
        });
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'conversation_id' => MessageOutputSchema::conversationId($schema),
            'text' => $schema->string()->description('The message text, up to 1000 characters. Required unless media_ids is given.'),
            'media_ids' => $schema->array()->items($schema->string())->description('Ids of fresh uploads to attach (one at most; none on Bluesky).'),
            'confirm' => $schema->boolean()->description('Must be true to actually send the message.'),
            'idempotency_key' => CommentOutputSchema::idempotencyKey($schema),
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'status' => $schema->string()->required()->description('sent'),
            'message' => MessageOutputSchema::message($schema)->required(),
        ];
    }
}
