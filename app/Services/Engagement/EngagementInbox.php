<?php

declare(strict_types=1);

namespace App\Services\Engagement;

use App\Enums\EngagementStatus;
use App\Enums\ReplyStatus;
use App\Enums\SendStatus;
use App\Exceptions\TokenRefreshException;
use App\Jobs\SendReply;
use App\Models\ConnectedAccount;
use App\Models\PostTargetReply;
use App\Services\Publishing\TokenManager;
use App\Support\ReplyListItem;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The engagement inbox (replies to our posts) and the actions on it, shared by
 * the web inbox and the MCP tools.
 */
class EngagementInbox
{
    public function __construct(
        private readonly EngagementConnectorRegistry $registry,
        private readonly TokenManager $tokens,
    ) {}

    /**
     * Scopes a reply query to the inbox view the filters describe.
     *
     * @param  array{account?: string, platform?: string, target?: string, post?: string, unread?: bool, archived?: bool}  $filters
     * @return Closure(Builder<PostTargetReply>): Builder<PostTargetReply>
     */
    public function filter(array $filters): Closure
    {
        $account = $filters['account'] ?? '';
        $platform = $filters['platform'] ?? '';
        $target = $filters['target'] ?? '';
        $post = $filters['post'] ?? '';
        $unread = $filters['unread'] ?? false;
        $archived = $filters['archived'] ?? false;

        return fn (Builder $query): Builder => $query
            ->where('is_ours', false)
            ->when(
                $archived,
                fn ($q) => $q->where('status', ReplyStatus::Archived->value),
                fn ($q) => $q->where('status', '!=', ReplyStatus::Archived->value),
            )
            ->when($unread && ! $archived, fn ($q) => $q->whereNull('read_at'))
            ->when($platform !== '', fn ($q) => $q->whereHas('target',
                fn ($t) => $t->where('platform', $platform)))
            ->when($target !== '', fn ($q) => $q->where('post_target_id', $target))
            ->when($post !== '', fn ($q) => $q->whereHas('target',
                fn ($t) => $t->where('post_id', $post)))
            ->when($account !== '', fn ($q) => $q->whereHas('target',
                fn ($t) => $t->where('connected_account_id', $account)));
    }

    /**
     * @param  callable(Builder<PostTargetReply>): Builder<PostTargetReply>  $apply
     * @param  array<string, mixed>  $options  Paginator options (path, query).
     * @return LengthAwarePaginator<int, non-empty-array<string, mixed>>
     */
    public function conversations(callable $apply, int $page, array $options = []): LengthAwarePaginator
    {
        $perPage = 25;
        $groupsQuery = $apply(PostTargetReply::query())
            ->selectRaw('post_target_id, conversation_remote_id')
            ->selectRaw('max(remote_created_at) as latest_remote_created_at')
            ->selectRaw('count(*) as reply_count')
            ->selectRaw('sum(case when read_at is null then 1 else 0 end) as unread_count')
            ->groupBy('post_target_id', 'conversation_remote_id');

        $total = DB::query()
            ->fromSub((clone $groupsQuery)->toBase(), 'conversation_groups')
            ->count();

        $groups = (clone $groupsQuery)
            ->orderByDesc('latest_remote_created_at')
            ->offset(($page - 1) * $perPage)
            ->limit($perPage)
            ->get();

        $latestReplies = $groups->isEmpty()
            ? new EloquentCollection
            : $apply(PostTargetReply::query()->with(['target.post', 'target.account']))
                ->where(function ($query) use ($groups): void {
                    foreach ($groups as $group) {
                        $query->orWhere(function ($query) use ($group): void {
                            $query
                                ->where('post_target_id', $group->post_target_id)
                                ->where('remote_created_at', $group->getAttribute('latest_remote_created_at'));

                            if ($group->conversation_remote_id === null) {
                                $query->whereNull('conversation_remote_id');

                                return;
                            }

                            $query->where('conversation_remote_id', $group->conversation_remote_id);
                        });
                    }
                })
                ->orderByDesc('remote_created_at')
                ->get()
                ->keyBy(fn (PostTargetReply $reply): string => $reply->post_target_id.':'.$reply->conversation_remote_id);

        $items = $groups
            ->map(function (PostTargetReply $group) use ($latestReplies): ?array {
                $latestReply = $latestReplies->get($group->post_target_id.':'.$group->conversation_remote_id);

                if (! $latestReply instanceof PostTargetReply) {
                    return null;
                }

                $unreadCount = (int) $group->getAttribute('unread_count');

                return [
                    ...ReplyListItem::make($latestReply),
                    'conversation_key' => $this->conversationKeyFor($latestReply),
                    'reply_count' => (int) $group->getAttribute('reply_count'),
                    'unread_count' => $unreadCount,
                    'is_read' => $unreadCount === 0,
                ];
            })
            ->filter()
            ->values();

        return new LengthAwarePaginator($items, $total, $perPage, $page, $options);
    }

    /**
     * The whole conversation the reply belongs to, oldest first. Reading it
     * marks its inbound replies read.
     *
     * @return array{post_excerpt: string|null, thread: array<int, array<string, mixed>>}
     */
    public function thread(PostTargetReply $reply): array
    {
        $onTarget = PostTargetReply::query()
            ->withoutGlobalScopes()
            ->where('workspace_id', $reply->workspace_id)
            ->where('post_target_id', $reply->post_target_id)
            ->with(['target.post', 'target.account'])
            ->get();

        $baseReply = $this->baseReplyFor($reply, $onTarget);
        $baseRemoteId = $baseReply->remote_reply_id;

        $conversation = $onTarget
            ->filter(fn (PostTargetReply $candidate): bool => $this->baseReplyFor($candidate, $onTarget)->remote_reply_id === $baseRemoteId)
            ->sortBy('remote_created_at');

        PostTargetReply::query()
            ->whereIn('id', $conversation->where('is_ours', false)->where('read_at', null)->pluck('id'))
            ->update(['read_at' => now()]);

        return [
            'post_excerpt' => $reply->target?->post?->excerpt(),
            'thread' => $conversation
                ->map(fn (PostTargetReply $r): array => ReplyListItem::make($r))
                ->values()
                ->all(),
        ];
    }

    public function markRead(PostTargetReply $reply): void
    {
        PostTargetReply::query()
            ->whereIn('id', $this->inboundRepliesForBaseThread($reply)->pluck('id'))
            ->update(['read_at' => now()]);
    }

    public function archive(PostTargetReply $reply): void
    {
        PostTargetReply::query()
            ->whereIn('id', $this->inboundRepliesForBaseThread($reply)->pluck('id'))
            ->update(['status' => ReplyStatus::Archived->value]);
    }

    /**
     * Post our reply. Returns our outgoing row, loaded for ReplyListItem.
     *
     * @param  list<string>  $mediaIds
     *
     * @throws EngagementActionFailed
     */
    public function respond(PostTargetReply $reply, string $text, array $mediaIds): PostTargetReply
    {
        $fallback = 'Could not post the reply.';
        $account = $reply->target?->account;

        if ($account?->isDisabled()) {
            $this->fail('respond', $reply, EngagementStatus::Unsupported, 'Account disabled in the workspace.', 'This account is disabled in the workspace. Enable it to reply.');
        }

        [$account, $credentials] = $this->connect('respond', $reply, $fallback);

        // A new reply replaces our failed attempts at this one; they never reached the platform.
        PostTargetReply::withoutGlobalScopes()
            ->where('post_target_id', $reply->post_target_id)
            ->where('parent_remote_id', $reply->remote_reply_id)
            ->where('is_ours', true)
            ->where('send_status', SendStatus::Failed->value)
            ->delete();

        $row = [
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

        if ($mediaIds === [] && ! $reply->platform->sendsRepliesInBackground()) {
            $result = $this->registry->for($reply->platform)->postReply($account, $reply, $text, $credentials);

            if (! $result->isOk()) {
                $this->fail('respond', $reply, $result->status, $result->message, $result->message ?? $fallback);
            }

            $reply->forceFill([
                'status' => ReplyStatus::Responded->value,
                'our_reply_remote_id' => $result->remoteReplyId,
            ])->save();

            $ourRow = PostTargetReply::withoutGlobalScopes()->create([
                ...$row,
                'remote_reply_id' => $result->remoteReplyId,
                'remote_cid' => $result->remoteCid,
            ]);
        } else {
            // Background path: create the outgoing row in a sending state, then dispatch.
            $ourRow = PostTargetReply::withoutGlobalScopes()->create([
                ...$row,
                'remote_reply_id' => 'pending:'.Str::uuid(),
                'send_status' => SendStatus::Sending->value,
            ]);

            SendReply::dispatch($ourRow->id, $reply->id, $mediaIds, $text, $reply->platform);
        }

        return $ourRow->load(['target.post', 'target.account']);
    }

    /**
     * @throws EngagementActionFailed
     */
    public function like(PostTargetReply $reply): void
    {
        if ($reply->liked_at !== null) {
            return;
        }

        [$account, $credentials] = $this->connect('like', $reply, 'Could not like this reply.');
        $result = $this->registry->for($reply->platform)->likeReply($account, $reply, $credentials);

        if (! $result->isOk()) {
            $this->fail('like', $reply, $result->status, $result->message, $result->message ?? 'Could not like this reply.');
        }

        $reply->forceFill(['liked_at' => now(), 'like_remote_id' => $result->remoteId])->save();
    }

    /**
     * @throws EngagementActionFailed
     */
    public function unlike(PostTargetReply $reply): void
    {
        if ($reply->liked_at === null) {
            return;
        }

        [$account, $credentials] = $this->connect('unlike', $reply, 'Could not remove the like.');
        $result = $this->registry->for($reply->platform)->unlikeReply($account, $reply, $reply->like_remote_id, $credentials);

        if (! $result->isOk()) {
            $this->fail('unlike', $reply, $result->status, $result->message, $result->message ?? 'Could not remove the like.');
        }

        $reply->forceFill(['liked_at' => null, 'like_remote_id' => null])->save();
    }

    /**
     * Delete one of our own replies from the platform and the inbox.
     *
     * @throws EngagementActionFailed
     */
    public function delete(PostTargetReply $reply): void
    {
        abort_unless($reply->is_ours, 403, 'Only your own replies can be deleted.');

        [$account, $credentials] = $this->connect('delete', $reply, 'Could not delete this reply.');
        $result = $this->registry->for($reply->platform)->deleteReply($account, $reply, $credentials);

        if (! $result->isOk()) {
            $this->fail('delete', $reply, $result->status, $result->message, $result->message ?? 'Could not delete this reply.');
        }

        $reply->delete();
    }

    /**
     * @return array{0: ConnectedAccount, 1: array<string, mixed>}
     *
     * @throws EngagementActionFailed
     */
    private function connect(string $action, PostTargetReply $reply, string $fallback): array
    {
        $account = $reply->target?->account;

        if ($account === null) {
            $this->fail($action, $reply, EngagementStatus::Unsupported, 'Account no longer connected.', 'This account is no longer connected.');
        }

        try {
            return [$account, $this->tokens->fresh($account)];
        } catch (TokenRefreshException) {
            $this->fail($action, $reply, EngagementStatus::AuthExpired, 'Token refresh failed.', 'Could not authenticate with the platform. Reconnect the account.');
        }
    }

    /**
     * Log why a reply action failed (so a platform rejection is diagnosable from
     * the logs, not only from the user's report), then throw it to the caller.
     *
     * @throws EngagementActionFailed
     */
    private function fail(string $action, PostTargetReply $reply, EngagementStatus $status, ?string $logMessage, string $userMessage): never
    {
        Log::warning('engagement.action.failed', [
            'action' => $action,
            'platform' => $reply->platform->value,
            'reply_id' => $reply->id,
            'workspace_id' => $reply->workspace_id,
            'status' => $status->value,
            'message' => $logMessage,
        ]);

        throw new EngagementActionFailed($status, $userMessage);
    }

    private function conversationKeyFor(PostTargetReply $reply): string
    {
        return $reply->post_target_id.':'.($reply->conversation_remote_id ?? $reply->remote_reply_id);
    }

    /**
     * @param  EloquentCollection<int, PostTargetReply>  $targetReplies
     */
    private function baseReplyFor(PostTargetReply $reply, EloquentCollection $targetReplies): PostTargetReply
    {
        static $indexCache = null;

        $indexCache ??= new \WeakMap;
        if (! isset($indexCache[$targetReplies])) {
            $indexCache[$targetReplies] = $targetReplies->keyBy('remote_reply_id');
        }

        $byRemoteId = $indexCache[$targetReplies];
        $rootRemoteId = $reply->target?->remote_id;
        $cursor = $reply;
        $visited = [];

        while (
            $cursor->parent_remote_id !== null
            && $cursor->parent_remote_id !== $rootRemoteId
            && $byRemoteId->has($cursor->parent_remote_id)
            && ! in_array($cursor->parent_remote_id, $visited, true)
        ) {
            $visited[] = $cursor->parent_remote_id;
            $cursor = $byRemoteId->get($cursor->parent_remote_id);
        }

        return $cursor;
    }

    /**
     * @return Collection<int, PostTargetReply>
     */
    private function inboundRepliesForBaseThread(PostTargetReply $reply): Collection
    {
        $targetReplies = PostTargetReply::query()
            ->where('post_target_id', $reply->post_target_id)
            ->with(['target.post', 'target.account'])
            ->get();
        $baseRemoteId = $this->baseReplyFor($reply, $targetReplies)->remote_reply_id;

        return $targetReplies->filter(
            fn (PostTargetReply $candidate): bool => ! $candidate->is_ours
                && $this->baseReplyFor($candidate, $targetReplies)->remote_reply_id === $baseRemoteId
        );
    }
}
