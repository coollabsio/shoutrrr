<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Concerns;

use App\Dto\Messaging\MessageActionResult;
use App\Mcp\Support\StoredToolError;
use App\Models\Conversation;
use App\Services\Messaging\MessageActions;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;

/**
 * Shared plumbing for DM tools: the lookup and the translation of a send
 * outcome into what `idempotent()` stores or releases.
 *
 * @mixin WorkspaceTool
 */
trait HandlesMessageActions
{
    protected const string NOT_BOUND = 'This connection is not bound to a workspace. Reconnect and select a workspace.';

    protected const string CONVERSATION_NOT_FOUND = 'No conversation with that id exists in this workspace.';

    /**
     * Call after bindWorkspace(): the lookup fails closed without it.
     */
    protected function findConversation(Request $request): ?Conversation
    {
        $id = $request->get('conversation_id');

        return is_string($id) ? app(MessageActions::class)->find($id) : null;
    }

    /**
     * A failed send as the closure result: a failure after the platform
     * request went out is stored and replayed (it may have been delivered
     * anyway); any other refusal, a closed window included, releases the key
     * so the same call can be retried.
     */
    protected function failedSend(MessageActionResult $result): Response|StoredToolError
    {
        $message = $result->message ?? 'Could not send the message.';

        if ($result->possiblySent) {
            return new StoredToolError(rtrim($message, '. ').'. It may have gone through anyway: check the conversation with get_conversation before trying again with a new idempotency_key.');
        }

        if ($result->retryAfter !== null) {
            $message = rtrim($message, '. ').". Retry after {$result->retryAfter} seconds.";
        }

        return Response::error($message);
    }
}
