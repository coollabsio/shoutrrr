<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Dto\Messaging\MessageActionResult;
use App\Enums\IdempotencyDisposition;
use App\Http\Controllers\Controller;
use App\Http\Middleware\IdempotentRequests;
use App\Models\Conversation;
use App\Models\DirectMessage;
use App\Services\Messaging\ConversationResponses;
use App\Services\Messaging\MessageActions;
use App\Support\DirectMessageView;
use App\Support\ReplyMediaRules;
use App\Support\SendDisposition;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Direct-message conversations in the DM inbox: list, read, send, mark read
 * and archive.
 *
 * Sending sets the idempotency disposition explicitly: the key is released
 * until the platform request may have gone out, so validation errors, a closed
 * reply window, refusals and rate limits can be retried with the same key,
 * while a success or a failure that may have been delivered anyway is stored
 * and replayed (spec §3.7).
 */
class ConversationsController extends Controller
{
    public function __construct(private readonly MessageActions $actions) {}

    /**
     * List conversations.
     *
     * Latest message first. Without `archived`, archived conversations are
     * left out; `archived=true` (or `1`) lists only archived ones. `can_reply_now` is false
     * once a platform's reply window (24 hours on Instagram and Facebook) has
     * closed or the account is disconnected or disabled.
     */
    #[QueryParameter('archived', description: '`true` or `1` lists only archived conversations; `false` or `0` (the default) leaves them out.', type: 'bool')]
    public function index(Request $request, ConversationResponses $responses): JsonResponse
    {
        return response()->json($responses->conversations($request->validate(ConversationResponses::listRules())));
    }

    /**
     * List a conversation's messages.
     *
     * Oldest first within a page; `next_cursor` fetches older messages.
     * Reading does not mark the conversation read.
     */
    public function messages(Request $request, string $id, ConversationResponses $responses): JsonResponse
    {
        $conversation = $this->findOrFail($id);

        return response()->json($responses->messages($conversation, $request->validate(ConversationResponses::pageRules())));
    }

    /**
     * Send a direct message.
     *
     * `media_ids` are fresh uploads from `POST /media` (or the video upload)
     * that nothing owns yet; Bluesky DMs take none. Returns 201 with the
     * message. A closed 24-hour reply window is 409. A 429 carries
     * `Retry-After` when the platform gave one. A 502 means the message may
     * have been delivered; check the conversation before sending again with a
     * new `Idempotency-Key`.
     */
    public function send(Request $request, string $id): JsonResponse
    {
        $this->release($request);
        $conversation = $this->findOrFail($id);

        $validated = $request->validate(ConversationResponses::sendRules($conversation));

        /** @var list<string> $mediaIds */
        $mediaIds = array_values($validated['media_ids'] ?? []);
        // Platform limits the rules cannot express (e.g. video mixed with images),
        // reported against `media_ids` rather than the service's own key.
        ReplyMediaRules::resolve($conversation->workspace_id, $conversation->platform, $mediaIds, ReplyMediaRules::KIND_DM, 'media_ids');

        $result = $this->actions->send($conversation, (string) ($validated['text'] ?? ''), $mediaIds);

        if ($result->windowClosed) {
            return response()->json(['status' => $result->status->value, 'message' => 'The 24-hour reply window has closed.'], 409);
        }

        $request->attributes->set(IdempotentRequests::DISPOSITION, SendDisposition::for($result->status, $result->possiblySent));

        if (! $result->isOk() || ! $result->row instanceof DirectMessage) {
            return $this->error($result);
        }

        return response()->json(['message' => DirectMessageView::make($result->row)], 201);
    }

    /**
     * Mark a conversation read.
     */
    public function read(string $id): Response
    {
        $this->actions->markRead($this->findOrFail($id));

        return response()->noContent();
    }

    /**
     * Archive a conversation.
     */
    public function archive(string $id): Response
    {
        $this->actions->archive($this->findOrFail($id));

        return response()->noContent();
    }

    private function findOrFail(string $id): Conversation
    {
        return $this->actions->find($id) ?? abort(404, 'No conversation with that id exists in this workspace.');
    }

    /**
     * Release the key until the send says otherwise: validation errors,
     * lookups that fail and a closed window never sent anything.
     */
    private function release(Request $request): void
    {
        $request->attributes->set(IdempotentRequests::DISPOSITION, IdempotencyDisposition::Release);
    }

    /**
     * `{status, message}` at the status the outcome maps to, with the
     * platform's `Retry-After` when it gave one. A failure after the platform
     * request went out tells the caller how to retry safely.
     */
    private function error(MessageActionResult $result): JsonResponse
    {
        $message = $result->message ?? 'Could not send the message.';

        if ($result->possiblySent) {
            $message = rtrim($message, '. ').'. It may have gone through anyway: check the conversation before trying again with a new Idempotency-Key.';
        }

        $response = response()->json(['status' => $result->status->value, 'message' => $message], $result->status->httpStatus());

        if ($result->retryAfter !== null) {
            $response->header('Retry-After', (string) $result->retryAfter);
        }

        return $response;
    }
}
