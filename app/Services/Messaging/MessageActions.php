<?php

declare(strict_types=1);

namespace App\Services\Messaging;

use App\Dto\Messaging\MessageActionResult;
use App\Dto\Messaging\MessageSendResult;
use App\Enums\EngagementStatus;
use App\Enums\MessageDirection;
use App\Enums\SendStatus;
use App\Exceptions\TokenRefreshException;
use App\Models\ConnectedAccount;
use App\Models\Conversation;
use App\Models\DirectMessage;
use App\Models\PostMedia;
use App\Services\Publishing\TokenManager;
use App\Support\ReplyMediaRules;
use App\Support\UuidKey;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Reads and writes on the DM inbox, shared by the web inbox, the REST API and
 * MCP.
 *
 * Sending guards, in order: the account must still be connected and enabled;
 * the platform's reply window must be open; a failed token refresh reports
 * `AuthExpired`. Failures are logged as `messaging.action.failed`.
 */
final readonly class MessageActions
{
    public function __construct(
        private MessageConnectorRegistry $registry,
        private TokenManager $tokens,
    ) {}

    /**
     * A conversation by id in the current workspace, or null. Fails closed when
     * no workspace is in Context, and on ids that are not UUIDs.
     */
    public function find(string $id): ?Conversation
    {
        $workspaceId = Context::get('workspace_id');

        if (! is_string($workspaceId) || $workspaceId === '') {
            return null;
        }

        $conversations = Conversation::query()
            ->withoutGlobalScopes()
            ->where('workspace_id', $workspaceId)
            ->with('account');

        return UuidKey::find($conversations, $id);
    }

    /**
     * One page of a conversation, newest first (keyset on `remote_created_at`
     * then `id`). Callers reverse each page to display it oldest first.
     *
     * @return CursorPaginator<int, DirectMessage>
     */
    public function messages(Conversation $conversation, ?string $cursor, int $limit): CursorPaginator
    {
        return DirectMessage::query()
            ->withoutGlobalScopes()
            ->where('workspace_id', $conversation->workspace_id)
            ->where('conversation_id', $conversation->id)
            ->with('media')
            ->orderByDesc('remote_created_at')
            ->orderByDesc('id')
            ->cursorPaginate($limit, ['*'], 'cursor', $cursor);
    }

    /**
     * @param  list<string>  $mediaIds
     *
     * @throws ValidationException when a media id is not usable here
     */
    public function send(Conversation $conversation, string $text, array $mediaIds): MessageActionResult
    {
        $media = array_values(ReplyMediaRules::resolve($conversation->workspace_id, $conversation->platform, $mediaIds, ReplyMediaRules::KIND_DM)->all());

        $account = $this->sendingAccount($conversation);

        if ($account instanceof MessageActionResult) {
            return $account;
        }

        try {
            $credentials = $this->tokens->fresh($account);
        } catch (TokenRefreshException) {
            return $this->refuse($conversation, EngagementStatus::AuthExpired, 'Could not authenticate with the platform. Reconnect the account.', 'Token refresh failed.');
        }

        $result = $this->registry->for($conversation->platform)->sendMessage($account, $conversation, $text, $credentials, $media);

        if (! $result->isOk()) {
            $this->logFailure($conversation, $result->status, $result->excerpt);

            if ($result->remoteMessageId !== null) {
                return MessageActionResult::partiallySent(
                    $result->status,
                    $result->excerpt,
                    $result->retryAfterSeconds,
                    $this->persistPartialSend($conversation, $account, $media, $result),
                );
            }

            return MessageActionResult::afterRequest($result->status, $result->excerpt, $result->retryAfterSeconds);
        }

        // The platform has the message now: if recording it fails, the outcome
        // must still read as possibly sent, or a retry would deliver it twice.
        try {
            $row = DirectMessage::create([
                'workspace_id' => $conversation->workspace_id,
                'conversation_id' => $conversation->id,
                'remote_message_id' => $result->remoteMessageId ?? 'pending:'.Str::uuid(),
                'direction' => MessageDirection::Outbound,
                'author_remote_id' => $account->remote_account_id,
                'text' => $text,
                'attachments' => [],
                'remote_created_at' => now(),
                'is_ours' => true,
                'send_status' => SendStatus::Sent,
                'our_remote_id' => $result->remoteMessageId,
            ]);

            $this->claimMedia($row, $media);
        } catch (Throwable $e) {
            report($e);
            $this->logFailure($conversation, EngagementStatus::Failed, 'Message sent but not recorded.');

            return MessageActionResult::afterRequest(EngagementStatus::Failed, 'The message was sent but could not be recorded.');
        }

        return MessageActionResult::ok($row);
    }

    /**
     * The refusal a send would get before any platform request (the account
     * is gone or disabled, or the reply window has closed), or null when it
     * can go ahead. Lets a caller ask for confirmation only for a message
     * that can actually be sent.
     */
    public function sendRefusal(Conversation $conversation): ?MessageActionResult
    {
        $account = $this->sendingAccount($conversation);

        return $account instanceof MessageActionResult ? $account : null;
    }

    public function markRead(Conversation $conversation): void
    {
        $conversation->forceFill(['read_at' => now(), 'unread_count' => 0])->save();
    }

    public function archive(Conversation $conversation): void
    {
        $conversation->forceFill(['archived_at' => now()])->save();
    }

    /**
     * The account a message is sent from, or the refusal when it is gone or
     * disabled or the reply window has closed.
     */
    private function sendingAccount(Conversation $conversation): ConnectedAccount|MessageActionResult
    {
        $account = $conversation->account;

        if ($account === null) {
            return $this->refuse($conversation, EngagementStatus::Unsupported, 'This account is no longer connected.', 'Account no longer connected.');
        }

        if ($account->isDisabled()) {
            return $this->refuse($conversation, EngagementStatus::Unsupported, 'This account is disabled in the workspace. Enable it to reply.', 'Account disabled in the workspace.');
        }

        if (! $conversation->canReplyNow()) {
            return MessageActionResult::windowClosed();
        }

        return $account;
    }

    /**
     * A Meta send can deliver the attachment and then fail on the text — the
     * remote thread already carries it, so this row (media claimed, text
     * empty since it never landed) keeps the local view honest and stops
     * `media:prune-uploads` from deleting an attachment the recipient can
     * already see, or the user from re-sending it as a duplicate.
     *
     * Returns null when recording it fails: the attachment is delivered either
     * way, so the caller must still report a partial send.
     *
     * @param  list<PostMedia>  $media
     */
    private function persistPartialSend(Conversation $conversation, ConnectedAccount $account, array $media, MessageSendResult $result): ?DirectMessage
    {
        try {
            $row = DirectMessage::create([
                'workspace_id' => $conversation->workspace_id,
                'conversation_id' => $conversation->id,
                'remote_message_id' => $result->remoteMessageId,
                'direction' => MessageDirection::Outbound,
                'author_remote_id' => $account->remote_account_id,
                'text' => '',
                'attachments' => [],
                'remote_created_at' => now(),
                'is_ours' => true,
                'send_status' => SendStatus::Sent,
                'our_remote_id' => $result->remoteMessageId,
            ]);

            $this->claimMedia($row, $media);
        } catch (Throwable $e) {
            report($e);
            $this->logFailure($conversation, $result->status, 'Attachment delivered but not recorded.');

            return null;
        }

        return $row;
    }

    /**
     * Hand the delivered attachments to the message that carried them.
     *
     * Otherwise they stay orphaned uploads, which `media:prune-uploads` deletes
     * after six hours — and the bubble renders them for as long as the thread
     * exists. Claiming them also fixes their order for `DirectMessage::media()`.
     *
     * @param  list<PostMedia>  $media
     */
    private function claimMedia(DirectMessage $message, array $media): void
    {
        foreach ($media as $position => $item) {
            $item->forceFill([
                'direct_message_id' => $message->id,
                'position' => $position,
            ])->save();
        }

        $message->setRelation('media', collect($media));
    }

    private function refuse(Conversation $conversation, EngagementStatus $status, string $message, string $logMessage): MessageActionResult
    {
        $this->logFailure($conversation, $status, $logMessage);

        return MessageActionResult::refused($status, $message);
    }

    private function logFailure(Conversation $conversation, EngagementStatus $status, ?string $message): void
    {
        Log::warning('messaging.action.failed', [
            'action' => 'send',
            'platform' => $conversation->platform->value,
            'conversation_id' => $conversation->id,
            'workspace_id' => $conversation->workspace_id,
            'status' => $status->value,
            'message' => $message,
        ]);
    }
}
