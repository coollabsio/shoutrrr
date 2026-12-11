<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Dto\Engagement\CommentActionResult;
use App\Enums\IdempotencyDisposition;
use App\Http\Controllers\Controller;
use App\Http\Middleware\IdempotentRequests;
use App\Models\PostTargetReply;
use App\Services\Engagement\CommentActions;
use App\Services\Engagement\CommentInbox;
use App\Support\CommentView;
use App\Support\ReplyMediaRules;
use App\Support\SendDisposition;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Actions on one comment: reply, like, unlike, and delete our own reply.
 *
 * Each sets the idempotency disposition explicitly: a key is released until
 * the platform request may have gone out, so validation errors, refusals and
 * rate limits can be retried with the same key, while a success or a failure
 * that may have posted anyway is stored and replayed (spec §3.7).
 */
class CommentsController extends Controller
{
    public function __construct(private readonly CommentInbox $inbox) {}

    /**
     * Reply to a comment.
     *
     * `media_ids` are fresh uploads from `POST /media` (or the video upload)
     * that nothing owns yet. A text reply posts now and returns 201. A reply
     * with media, or on a platform that builds replies in the background,
     * returns 202 with `send_status: "sending"`: poll the thread for the
     * outcome. A 502 means the reply may have been posted; check the thread
     * before sending again with a new `Idempotency-Key`.
     */
    public function reply(Request $request, string $id, CommentActions $actions): JsonResponse
    {
        $this->release($request);
        $comment = $this->findCommentOrFail($id);
        $max = $comment->target?->account?->maxTextLength() ?? $comment->platform->maxLength();

        $validated = $request->validate([
            'text' => ['required_without:media_ids', 'nullable', 'string', 'max:'.$max],
            ...ReplyMediaRules::rules($comment->workspace_id, $comment->platform, ReplyMediaRules::KIND_REPLY, 'media_ids'),
        ]);

        /** @var list<string> $mediaIds */
        $mediaIds = array_values($validated['media_ids'] ?? []);
        // Platform limits the rules cannot express (e.g. video mixed with images),
        // reported against `media_ids` rather than the service's own key.
        ReplyMediaRules::resolve($comment->workspace_id, $comment->platform, $mediaIds, ReplyMediaRules::KIND_REPLY, 'media_ids');

        $result = $actions->reply($comment, (string) ($validated['text'] ?? ''), $mediaIds);
        $this->dispose($request, $result);

        if (! $result->isOk() || ! $result->row instanceof PostTargetReply) {
            return $this->error($result, 'Could not post the reply.');
        }

        $row = $result->row->load(['target.post', 'target.account', 'media']);

        if ($result->background) {
            return response()->json(['comment' => CommentView::make($row), 'send_status' => 'sending'], 202);
        }

        return response()->json(['comment' => CommentView::make($row)], 201);
    }

    /**
     * Like a comment.
     */
    public function like(Request $request, string $id, CommentActions $actions): JsonResponse
    {
        $this->release($request);
        $comment = $this->findCommentOrFail($id);

        $result = $actions->like($comment);
        $this->dispose($request, $result);

        return $result->isOk()
            ? response()->json(['comment' => CommentView::make($comment->load('media'))])
            : $this->error($result, 'Could not like this comment.');
    }

    /**
     * Remove a like from a comment.
     */
    public function unlike(Request $request, string $id, CommentActions $actions): JsonResponse
    {
        $this->release($request);
        $comment = $this->findCommentOrFail($id);

        $result = $actions->unlike($comment);
        $this->dispose($request, $result);

        return $result->isOk()
            ? response()->json(['comment' => CommentView::make($comment->load('media'))])
            : $this->error($result, 'Could not remove the like.');
    }

    /**
     * Delete one of our replies.
     *
     * Only replies we sent (`is_ours`) can be deleted; anything else is 403.
     */
    public function destroy(Request $request, string $id, CommentActions $actions): Response|JsonResponse
    {
        $this->release($request);
        $comment = $this->findCommentOrFail($id);

        abort_unless($comment->is_ours, 403, 'Only your own replies can be deleted.');

        $result = $actions->deleteOurReply($comment);
        $this->dispose($request, $result);

        return $result->isOk() ? response()->noContent() : $this->error($result, 'Could not delete this reply.');
    }

    private function findCommentOrFail(string $id): PostTargetReply
    {
        return $this->inbox->find($id) ?? abort(404, 'No comment with that id exists in this workspace.');
    }

    /**
     * Release the key until the action says otherwise: validation errors and
     * lookups that fail never sent anything.
     */
    private function release(Request $request): void
    {
        $request->attributes->set(IdempotentRequests::DISPOSITION, IdempotencyDisposition::Release);
    }

    private function dispose(Request $request, CommentActionResult $result): void
    {
        $request->attributes->set(IdempotentRequests::DISPOSITION, SendDisposition::for($result->status, $result->possiblySent));
    }

    /**
     * `{status, message}` at the status the outcome maps to. A failure after
     * the platform request went out tells the caller how to retry safely.
     */
    private function error(CommentActionResult $result, string $fallback): JsonResponse
    {
        $message = $result->message ?? $fallback;

        if ($result->possiblySent) {
            $message = rtrim($message, '. ').'. It may have gone through anyway: check the thread before trying again with a new Idempotency-Key.';
        }

        return response()->json(['status' => $result->status->value, 'message' => $message], $result->status->httpStatus());
    }
}
