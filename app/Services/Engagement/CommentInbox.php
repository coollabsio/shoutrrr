<?php

declare(strict_types=1);

namespace App\Services\Engagement;

use App\Enums\ReplyStatus;
use App\Models\PostTargetReply;
use App\Support\UuidKey;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use WeakMap;

/**
 * Reads over the comment inbox: filtering, the per-thread list, and thread
 * assembly. Every method here is side-effect free; marking a thread read is
 * the caller's job (the web thread endpoint does it, the API never does).
 */
final class CommentInbox
{
    /**
     * Scopes a reply query to the inbox view the filters describe. `status` is
     * the API's spelling (`unread|read|archived|all`) and, when given, wins over
     * the web's `unread`/`archived` flags. With neither, the view is everything
     * not archived. A malformed id in a filter matches nothing.
     *
     * @param  array{account?: string|null, platform?: string|null, target?: string|null, post?: string|null, unread?: bool|null, archived?: bool|null, status?: string|null}  $filters
     * @return Closure(Builder<PostTargetReply>): Builder<PostTargetReply>
     */
    public function filter(array $filters): Closure
    {
        $account = (string) ($filters['account'] ?? '');
        $platform = (string) ($filters['platform'] ?? '');
        $target = (string) ($filters['target'] ?? '');
        $post = (string) ($filters['post'] ?? '');
        $status = (string) ($filters['status'] ?? '');

        [$archived, $unread, $read, $anyState] = match ($status) {
            'unread' => [false, true, false, false],
            'read' => [false, false, true, false],
            'archived' => [true, false, false, false],
            'all' => [false, false, false, true],
            default => [(bool) ($filters['archived'] ?? false), (bool) ($filters['unread'] ?? false), false, false],
        };

        return fn (Builder $query): Builder => $query
            ->where('is_ours', false)
            ->when(! $anyState, fn ($q) => $q->when(
                $archived,
                fn ($q) => $q->where('status', ReplyStatus::Archived->value),
                fn ($q) => $q->where('status', '!=', ReplyStatus::Archived->value),
            ))
            ->when($unread && ! $archived, fn ($q) => $q->whereNull('read_at'))
            ->when($read, fn ($q) => $q->whereNotNull('read_at'))
            ->when($platform !== '', fn ($q) => $q->whereHas('target',
                fn ($t) => $t->where('platform', $platform)))
            ->when($target !== '', fn ($q) => $q->whereIn('post_target_id', UuidKey::only($target)))
            ->when($post !== '', fn ($q) => $q->whereHas('target',
                fn ($t) => $t->whereIn('post_id', UuidKey::only($post))))
            ->when($account !== '', fn ($q) => $q->whereHas('target',
                fn ($t) => $t->whereIn('connected_account_id', UuidKey::only($account))));
    }

    /**
     * One page of conversations, newest activity first, grouped exactly as the
     * web inbox groups them (post target + conversation root). Each item is the
     * conversation's latest matching reply plus its counts.
     *
     * @param  array{account?: string|null, platform?: string|null, target?: string|null, post?: string|null, unread?: bool|null, archived?: bool|null, status?: string|null}  $filters
     * @return LengthAwarePaginator<int, array{reply: PostTargetReply, conversation_key: string, reply_count: int, unread_count: int}>
     */
    public function threads(array $filters, int $page, int $perPage): LengthAwarePaginator
    {
        $groupsQuery = $this->groups($filters);

        $total = DB::query()
            ->fromSub((clone $groupsQuery)->toBase(), 'conversation_groups')
            ->count();

        $groups = (clone $groupsQuery)
            ->orderByDesc('latest_remote_created_at')
            ->offset(($page - 1) * $perPage)
            ->limit($perPage)
            ->get();

        return new LengthAwarePaginator($this->withLatestReplies($filters, $groups), $total, $perPage, $page);
    }

    /**
     * The same conversations as threads(), paged by a keyset on the latest
     * activity, the post target and the conversation's first reply. Unlike a page
     * number, the next page starts after the last conversation seen, so reading
     * or archiving the ones on a page doesn't make the next one skip any.
     *
     * @param  array{account?: string|null, platform?: string|null, target?: string|null, post?: string|null, unread?: bool|null, archived?: bool|null, status?: string|null}  $filters
     * @return array{items: list<array{reply: PostTargetReply, conversation_key: string, reply_count: int, unread_count: int}>, next_cursor: string|null}
     */
    public function threadsAfter(array $filters, ?string $cursor, int $perPage): array
    {
        $page = DB::query()
            ->fromSub($this->groups($filters)->toBase(), 'conversation_groups')
            ->orderByDesc('sort_at')
            ->orderByDesc('post_target_id')
            ->orderByDesc('first_id')
            ->cursorPaginate($perPage, ['*'], 'cursor', $cursor);

        return [
            'items' => $this->withLatestReplies($filters, $page->items()),
            'next_cursor' => $page->nextCursor()?->encode(),
        ];
    }

    /**
     * One row per conversation that has a matching reply, with its counts.
     *
     * @param  array{account?: string|null, platform?: string|null, target?: string|null, post?: string|null, unread?: bool|null, archived?: bool|null, status?: string|null}  $filters
     * @return Builder<PostTargetReply>
     */
    private function groups(array $filters): Builder
    {
        return ($this->filter($filters))(PostTargetReply::query())
            ->selectRaw('post_target_id, conversation_remote_id')
            ->selectRaw('max(remote_created_at) as latest_remote_created_at')
            // A conversation with no timestamps sorts last instead of being left out of a keyset.
            ->selectRaw("coalesce(max(remote_created_at), '1970-01-01 00:00:00') as sort_at")
            // Unique per conversation, since every reply belongs to one: the last tie-breaker.
            ->selectRaw('min(cast(id as char(36))) as first_id')
            ->selectRaw('count(*) as reply_count')
            ->selectRaw('sum(case when read_at is null then 1 else 0 end) as unread_count')
            ->groupBy('post_target_id', 'conversation_remote_id');
    }

    /**
     * Pair each conversation row with its latest matching reply, in the same order.
     *
     * @param  array{account?: string|null, platform?: string|null, target?: string|null, post?: string|null, unread?: bool|null, archived?: bool|null, status?: string|null}  $filters
     * @param  iterable<int, object>  $rows
     * @return list<array{reply: PostTargetReply, conversation_key: string, reply_count: int, unread_count: int}>
     */
    private function withLatestReplies(array $filters, iterable $rows): array
    {
        $groups = collect($rows);

        if ($groups->isEmpty()) {
            return [];
        }

        $latestReplies = ($this->filter($filters))(PostTargetReply::query()->with(['target.post', 'target.account']))
            ->where(function ($query) use ($groups): void {
                foreach ($groups as $group) {
                    $query->orWhere(function ($query) use ($group): void {
                        $query
                            ->where('post_target_id', data_get($group, 'post_target_id'))
                            ->where('remote_created_at', data_get($group, 'latest_remote_created_at'));

                        if (data_get($group, 'conversation_remote_id') === null) {
                            $query->whereNull('conversation_remote_id');

                            return;
                        }

                        $query->where('conversation_remote_id', data_get($group, 'conversation_remote_id'));
                    });
                }
            })
            ->orderByDesc('remote_created_at')
            ->get()
            ->keyBy(fn (PostTargetReply $reply): string => $reply->post_target_id.':'.$reply->conversation_remote_id);

        return array_values($groups
            ->map(function (object $group) use ($latestReplies): ?array {
                $latestReply = $latestReplies->get(data_get($group, 'post_target_id').':'.data_get($group, 'conversation_remote_id'));

                if (! $latestReply instanceof PostTargetReply) {
                    return null;
                }

                return [
                    'reply' => $latestReply,
                    'conversation_key' => $this->conversationKey($latestReply),
                    'reply_count' => (int) data_get($group, 'reply_count'),
                    'unread_count' => (int) data_get($group, 'unread_count'),
                ];
            })
            ->filter()
            ->all());
    }

    /**
     * A comment by id in the current workspace, or null. Fails closed when no
     * workspace is in Context, and on ids that are not UUIDs (Postgres would
     * reject the comparison outright).
     */
    public function find(string $id): ?PostTargetReply
    {
        $workspaceId = Context::get('workspace_id');

        if (! is_string($workspaceId) || $workspaceId === '') {
            return null;
        }

        $replies = PostTargetReply::query()
            ->withoutGlobalScopes()
            ->where('workspace_id', $workspaceId)
            ->with(['target.post', 'target.account']);

        return UuidKey::find($replies, $id);
    }

    /**
     * Every reply (ours included) in the thread `$reply` belongs to, oldest
     * first. Pure: nothing is marked read.
     *
     * @return Collection<int, PostTargetReply>
     */
    public function thread(PostTargetReply $reply): Collection
    {
        $onTarget = PostTargetReply::query()
            ->withoutGlobalScopes()
            ->where('workspace_id', $reply->workspace_id)
            ->where('post_target_id', $reply->post_target_id)
            ->with(['target.post', 'target.account'])
            ->get();

        $baseRemoteId = $this->baseReplyFor($reply, $onTarget)->remote_reply_id;

        return $onTarget
            ->filter(fn (PostTargetReply $candidate): bool => $this->baseReplyFor($candidate, $onTarget)->remote_reply_id === $baseRemoteId)
            ->sortBy('remote_created_at')
            ->values();
    }

    /**
     * The incoming (not ours) replies in `$reply`'s thread: what read and
     * archive act on.
     *
     * @return Collection<int, PostTargetReply>
     */
    public function inboundInThread(PostTargetReply $reply): Collection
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

    public function conversationKey(PostTargetReply $reply): string
    {
        return $reply->post_target_id.':'.($reply->conversation_remote_id ?? $reply->remote_reply_id);
    }

    /**
     * Walk up from `$reply` to the top-level reply under the post. The remote-id
     * index is built once per collection, since this runs for every candidate.
     *
     * @param  EloquentCollection<int, PostTargetReply>  $targetReplies
     */
    public function baseReplyFor(PostTargetReply $reply, EloquentCollection $targetReplies): PostTargetReply
    {
        static $indexCache = null;

        $indexCache ??= new WeakMap;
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
}
