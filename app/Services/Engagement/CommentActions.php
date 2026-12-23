<?php

declare(strict_types=1);

namespace App\Services\Engagement;

use App\Dto\Engagement\CommentActionResult;
use App\Enums\EngagementStatus;
use App\Enums\Platform;
use App\Enums\ReplyStatus;
use App\Enums\SendStatus;
use App\Exceptions\TokenRefreshException;
use App\Jobs\SendReply;
use App\Models\ConnectedAccount;
use App\Models\PostMedia;
use App\Models\PostTargetReply;
use App\Services\Publishing\TokenManager;
use App\Support\ReplyMediaRules;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Writes on the comment inbox, shared by the web inbox, the REST API and MCP.
 *
 * Guards, in order: the account must still be connected (every platform
 * action); a reply also needs the account enabled; a failed token refresh
 * reports `AuthExpired`. Failures are logged as `engagement.action.failed`.
 */
final readonly class CommentActions
{
    public function __construct(
        private EngagementConnectorRegistry $registry,
        private TokenManager $tokens,
        private CommentInbox $inbox,
    ) {}

    /**
     * Reply to a comment. Text-only replies post in the request; replies with
     * media, and every reply on a platform that builds replies in the
     * background, go through `SendReply`, which links the media to our row
     * once the platform has it.
     *
     * @param  list<string>  $mediaIds
     *
     * @throws ValidationException when a media id is not usable here
     */
    public function reply(PostTargetReply $reply, string $text, array $mediaIds): CommentActionResult
    {
        $mediaIds = array_values(ReplyMediaRules::resolve($reply->workspace_id, $reply->platform, $mediaIds)
            ->map(fn (PostMedia $media): string => $media->id)
            ->all());

        $account = $this->replyingAccount($reply);

        if ($account instanceof CommentActionResult) {
            return $account;
        }

        try {
            $credentials = $this->credentialsFor($account);
        } catch (TokenRefreshException) {
            return $this->refuse('respond', $reply, EngagementStatus::AuthExpired, 'Could not authenticate with the platform. Reconnect the account.', 'Token refresh failed.');
        }

        // A new reply replaces our failed attempts at this one; they never reached the platform.
        PostTargetReply::withoutGlobalScopes()
            ->where('post_target_id', $reply->post_target_id)
            ->where('parent_remote_id', $reply->remote_reply_id)
            ->where('is_ours', true)
            ->where('send_status', SendStatus::Failed->value)
            ->delete();

        if ($mediaIds === [] && ! $reply->platform->sendsRepliesInBackground()) {
            $result = $this->registry->for($reply->platform)->postReply($account, $reply, $text, $credentials);

            if (! $result->isOk()) {
                $this->logFailure('respond', $reply, $result->status, $result->message);

                return CommentActionResult::afterRequest($result->status, $result->message);
            }

            // The platform has the reply now: if recording it fails, the outcome
            // must still read as possibly sent, or a retry would post it twice.
            try {
                $reply->forceFill([
                    'status' => ReplyStatus::Responded->value,
                    'our_reply_remote_id' => $result->remoteReplyId,
                ])->save();

                $ourRow = PostTargetReply::withoutGlobalScopes()->create([
                    ...$this->ourRowAttributes($reply, $account, $text),
                    'remote_reply_id' => $result->remoteReplyId,
                    'remote_cid' => $result->remoteCid,
                ]);
            } catch (Throwable $e) {
                report($e);
                $this->logFailure('respond', $reply, EngagementStatus::Failed, 'Reply posted but not recorded.');

                return CommentActionResult::afterRequest(EngagementStatus::Failed, 'The reply was sent but could not be recorded.');
            }

            return CommentActionResult::ok($ourRow);
        }

        // Background path: create the outgoing row in a sending state, holding its
        // media from the start so no other send or delete can take it, then dispatch.
        $ourRow = DB::transaction(function () use ($reply, $account, $text, $mediaIds): PostTargetReply {
            $ourRow = PostTargetReply::withoutGlobalScopes()->create([
                ...$this->ourRowAttributes($reply, $account, $text),
                'remote_reply_id' => 'pending:'.Str::uuid(),
                'send_status' => SendStatus::Sending->value,
            ]);

            $claimed = PostMedia::withoutGlobalScopes()
                ->where('workspace_id', $reply->workspace_id)
                ->whereKey($mediaIds)
                ->whereNull('post_id')
                ->whereNull('direct_message_id')
                ->whereNull('post_target_reply_id')
                ->update(['post_target_reply_id' => $ourRow->id]);

            if ($claimed !== count($mediaIds)) {
                // Another send took some of it since it was checked.
                throw ValidationException::withMessages(['media' => 'This media is already attached to a post, reply or message. Upload it again.']);
            }

            return $ourRow;
        });

        try {
            SendReply::dispatch($ourRow->id, $reply->id, $mediaIds, $text, $reply->platform);
        } catch (Throwable $e) {
            // No job will ever settle the row, so settle it here and free the media.
            rescue(fn () => DB::transaction(function () use ($ourRow): void {
                $ourRow->forceFill(['send_status' => SendStatus::Failed->value, 'send_error' => 'The reply could not be queued. Try again.'])->save();
                PostMedia::withoutGlobalScopes()->where('post_target_reply_id', $ourRow->id)->update(['post_target_reply_id' => null]);
            }));

            throw $e;
        }

        return CommentActionResult::ok($ourRow, background: true);
    }

    /**
     * The refusal a reply would get before any platform request (the account
     * is gone or disabled), or null when it can go ahead. Lets a caller ask
     * for confirmation only for a reply that can actually be sent.
     */
    public function replyRefusal(PostTargetReply $reply): ?CommentActionResult
    {
        $account = $this->replyingAccount($reply);

        return $account instanceof CommentActionResult ? $account : null;
    }

    public function like(PostTargetReply $reply): CommentActionResult
    {
        if ($reply->liked_at !== null) {
            return CommentActionResult::ok($reply);
        }

        $prepared = $this->accountAndCredentials('like', $reply);

        if ($prepared instanceof CommentActionResult) {
            return $prepared;
        }

        [$account, $credentials] = $prepared;
        $result = $this->registry->for($reply->platform)->likeReply($account, $reply, $credentials);

        if (! $result->isOk()) {
            $this->logFailure('like', $reply, $result->status, $result->message);

            return CommentActionResult::afterRequest($result->status, $result->message);
        }

        $reply->forceFill(['liked_at' => now(), 'like_remote_id' => $result->remoteId])->save();

        return CommentActionResult::ok($reply);
    }

    public function unlike(PostTargetReply $reply): CommentActionResult
    {
        if ($reply->liked_at === null) {
            return CommentActionResult::ok($reply);
        }

        $prepared = $this->accountAndCredentials('unlike', $reply);

        if ($prepared instanceof CommentActionResult) {
            return $prepared;
        }

        [$account, $credentials] = $prepared;
        $result = $this->registry->for($reply->platform)->unlikeReply($account, $reply, $reply->like_remote_id, $credentials);

        if (! $result->isOk()) {
            $this->logFailure('unlike', $reply, $result->status, $result->message);

            return CommentActionResult::afterRequest($result->status, $result->message);
        }

        $reply->forceFill(['liked_at' => null, 'like_remote_id' => null])->save();

        return CommentActionResult::ok($reply);
    }

    /**
     * Delete one of our own replies from the platform and the inbox.
     *
     * @throws AuthorizationException when the comment is not ours
     */
    public function deleteOurReply(PostTargetReply $reply): CommentActionResult
    {
        if (! $reply->is_ours) {
            throw new AuthorizationException('Only your own replies can be deleted.');
        }

        $prepared = $this->accountAndCredentials('delete', $reply);

        if ($prepared instanceof CommentActionResult) {
            return $prepared;
        }

        [$account, $credentials] = $prepared;
        $result = $this->registry->for($reply->platform)->deleteReply($account, $reply, $credentials);

        if (! $result->isOk()) {
            $this->logFailure('delete', $reply, $result->status, $result->message);

            return CommentActionResult::afterRequest($result->status, $result->message);
        }

        $reply->delete();

        return CommentActionResult::ok();
    }

    public function markThreadRead(PostTargetReply $reply): void
    {
        PostTargetReply::query()
            ->whereIn('id', $this->inbox->inboundInThread($reply)->pluck('id'))
            ->update(['read_at' => now()]);
    }

    public function archiveThread(PostTargetReply $reply): void
    {
        PostTargetReply::query()
            ->whereIn('id', $this->inbox->inboundInThread($reply)->pluck('id'))
            ->update(['status' => ReplyStatus::Archived->value]);
    }

    /**
     * Mark every unread comment matching the inbox filters read.
     *
     * @param  array{account?: string|null, platform?: string|null, target?: string|null, post?: string|null, unread?: bool|null, archived?: bool|null, status?: string|null}  $filters
     * @return int how many comments changed
     */
    public function markAllRead(array $filters): int
    {
        return $this->inbox->filter($filters)(PostTargetReply::query())
            ->whereNull('read_at')
            ->update(['read_at' => now()]);
    }

    /**
     * @return array<string, mixed>
     */
    private function ourRowAttributes(PostTargetReply $reply, ConnectedAccount $account, string $text): array
    {
        return [
            'workspace_id' => $reply->workspace_id,
            'post_target_id' => $reply->post_target_id,
            'platform' => $reply->platform,
            'parent_remote_id' => $reply->remote_reply_id,
            'conversation_remote_id' => $reply->conversationRemoteIdForChild(),
            'author_handle' => $account->handle ?? '',
            'author_name' => $account->display_name,
            'author_avatar_url' => $account->avatar_url,
            'text' => $text,
            'remote_created_at' => now(),
            'read_at' => now(),
            'status' => ReplyStatus::Pending->value,
            'is_ours' => true,
            'fetched_at' => now(),
        ];
    }

    /**
     * The account a reply is sent from, or the refusal when it is gone or
     * disabled.
     */
    private function replyingAccount(PostTargetReply $reply): ConnectedAccount|CommentActionResult
    {
        $account = $reply->target?->account;

        if ($account === null) {
            return $this->refuse('respond', $reply, EngagementStatus::Unsupported, 'This account is no longer connected.', 'Account no longer connected.');
        }

        if ($account->isDisabled()) {
            return $this->refuse('respond', $reply, EngagementStatus::Unsupported, 'This account is disabled in the workspace. Enable it to reply.', 'Account disabled in the workspace.');
        }

        return $account;
    }

    /**
     * The account-missing and token guards shared by like, unlike and delete.
     * They skip the disabled-account guard, as the web inbox always has.
     *
     * @return array{0: ConnectedAccount, 1: array<string, mixed>}|CommentActionResult
     */
    private function accountAndCredentials(string $action, PostTargetReply $reply): array|CommentActionResult
    {
        $account = $reply->target?->account;

        if ($account === null) {
            return $this->refuse($action, $reply, EngagementStatus::Unsupported, 'This account is no longer connected.', 'Account no longer connected.');
        }

        try {
            return [$account, $this->credentialsFor($account)];
        } catch (TokenRefreshException) {
            return $this->refuse($action, $reply, EngagementStatus::AuthExpired, 'Could not authenticate with the platform. Reconnect the account.', 'Token refresh failed.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function credentialsFor(ConnectedAccount $account): array
    {
        return in_array($account->platform, [Platform::X, Platform::Bluesky, Platform::LinkedIn, Platform::Facebook, Platform::Instagram, Platform::Threads], true)
            ? $this->tokens->fresh($account)
            : [];
    }

    private function refuse(string $action, PostTargetReply $reply, EngagementStatus $status, string $message, string $logMessage): CommentActionResult
    {
        $this->logFailure($action, $reply, $status, $logMessage);

        return CommentActionResult::refused($status, $message);
    }

    /**
     * Record why a reply action failed, so a like that the platform rejects is
     * diagnosable from the logs rather than only from the user's report.
     */
    private function logFailure(string $action, PostTargetReply $reply, EngagementStatus $status, ?string $message): void
    {
        Log::warning('engagement.action.failed', [
            'action' => $action,
            'platform' => $reply->platform->value,
            'reply_id' => $reply->id,
            'workspace_id' => $reply->workspace_id,
            'status' => $status->value,
            'message' => $message,
        ]);
    }
}
