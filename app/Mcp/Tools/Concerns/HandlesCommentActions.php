<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Concerns;

use App\Dto\Engagement\CommentActionResult;
use App\Mcp\Support\StoredToolError;
use App\Models\PostTargetReply;
use App\Services\Engagement\CommentInbox;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;

/**
 * Shared plumbing for comment tools: the lookup and the translation of an
 * action outcome into what `idempotent()` stores or releases.
 *
 * @mixin WorkspaceTool
 */
trait HandlesCommentActions
{
    protected const string NOT_BOUND = 'This connection is not bound to a workspace. Reconnect and select a workspace.';

    protected const string COMMENT_NOT_FOUND = 'No comment with that id exists in this workspace.';

    /**
     * Call after bindWorkspace(): the inbox lookup fails closed without it.
     */
    protected function findComment(Request $request, string $argument): ?PostTargetReply
    {
        $id = $request->get($argument);

        return is_string($id) ? app(CommentInbox::class)->find($id) : null;
    }

    /**
     * A failed outcome as the closure result: a failure after the platform
     * request went out is stored and replayed (it may have posted anyway); any
     * other refusal releases the key so the same call can be retried.
     */
    protected function failedOutcome(CommentActionResult $result, string $fallback): Response|StoredToolError
    {
        $message = $result->message ?? $fallback;

        if ($result->possiblySent) {
            return new StoredToolError(rtrim($message, '. ').'. It may have gone through anyway: check the thread before trying again with a new idempotency_key.');
        }

        return Response::error($message);
    }
}
