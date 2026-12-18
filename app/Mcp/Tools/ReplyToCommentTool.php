<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Dto\Engagement\CommentActionResult;
use App\Mcp\Schemas\CommentOutputSchema;
use App\Mcp\Support\StoredToolError;
use App\Mcp\Tools\Concerns\HandlesCommentActions;
use App\Mcp\Tools\Concerns\WorkspaceTool;
use App\Mcp\Tools\Concerns\WritesEngagement;
use App\Models\PostTargetReply;
use App\Services\Engagement\CommentActions;
use App\Support\CommentView;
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

#[Description('Publicly reply to a comment. Irreversible and outward-facing. Requires confirm=true. Text replies post now (status "sent"); replies with media, or on platforms that send in the background, return status "sending": read the thread for the outcome. A failure that says it may have gone through must be checked in the thread before retrying with a new idempotency_key.')]
#[IsOpenWorld]
#[IsDestructive(false)]
class ReplyToCommentTool extends WorkspaceTool
{
    use HandlesCommentActions;
    use WritesEngagement;

    public function handle(Request $request, CommentActions $actions): Response|ResponseFactory
    {
        if ($this->bindWorkspace($request) === null) {
            return Response::error(self::NOT_BOUND);
        }

        if ($denied = $this->requireWriteAccess($request)) {
            return $denied;
        }

        return $this->idempotent($request, function () use ($request, $actions): array|Response|StoredToolError {
            $comment = $this->findComment($request, 'comment_id');

            if (! $comment instanceof PostTargetReply) {
                return Response::error(self::COMMENT_NOT_FOUND);
            }

            $max = $comment->target?->account?->maxTextLength() ?? $comment->platform->maxLength();
            $validated = $request->validate([
                'comment_id' => ['required', 'string'],
                'text' => ['required_without:media_ids', 'nullable', 'string', 'max:'.$max],
                'confirm' => ['boolean'],
                ...ReplyMediaRules::rules($comment->workspace_id, $comment->platform, ReplyMediaRules::KIND_REPLY, 'media_ids'),
            ]);

            /** @var list<string> $mediaIds */
            $mediaIds = array_values($validated['media_ids'] ?? []);
            ReplyMediaRules::resolve($comment->workspace_id, $comment->platform, $mediaIds, ReplyMediaRules::KIND_REPLY, 'media_ids');

            // Refusals that need no platform request come before the
            // confirmation, so a human is never asked to approve a reply
            // that cannot be sent.
            if (($refusal = $actions->replyRefusal($comment)) instanceof CommentActionResult) {
                return $this->failedOutcome($refusal, 'Could not post the reply.');
            }

            $text = (string) ($validated['text'] ?? '');
            $account = $comment->target?->account;
            // Stored handles already carry their '@'.
            $handle = $account === null ? 'your account' : ltrim($account->handle, '@');
            $consequence = sprintf(
                'This will publicly reply as @%s on %s to @%s: "%s" with %d media.',
                $handle,
                $comment->platform->label(),
                ltrim($comment->author_handle, '@'),
                Str::limit($text, 80),
                count($mediaIds),
            );

            if ($unconfirmed = $this->requireConfirmation($request, $consequence)) {
                return $unconfirmed;
            }

            $result = $actions->reply($comment, $text, $mediaIds);

            if (! $result->isOk() || ! $result->row instanceof PostTargetReply) {
                return $this->failedOutcome($result, 'Could not post the reply.');
            }

            return [
                'status' => $result->background ? 'sending' : 'sent',
                'comment' => CommentView::make($result->row->load(['target.post', 'target.account', 'media'])),
            ];
        });
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'comment_id' => $schema->string()->description('Id of the comment to reply to (from get_comment_thread).')->required(),
            'text' => $schema->string()->description('The reply text. Required unless media_ids is given.'),
            'media_ids' => $schema->array()->items($schema->string())->description('Ids of fresh uploads to attach, where the platform allows media in replies.'),
            'confirm' => $schema->boolean()->description('Must be true to actually post the reply.'),
            'idempotency_key' => CommentOutputSchema::idempotencyKey($schema),
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'status' => $schema->string()->required()->description('sent, or sending when the reply is still being delivered.'),
            'comment' => CommentOutputSchema::comment($schema)->required(),
        ];
    }
}
