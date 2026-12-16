<?php

declare(strict_types=1);

namespace App\Services\Engagement;

use App\Dto\Engagement\FetchedReply;
use App\Dto\Engagement\ReplyFetchResult;
use App\Events\CommentReceived;
use App\Jobs\FetchAccountReplies;
use App\Jobs\FetchPostTargetReplies;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\PostTargetReply;
use App\Notifications\NewRepliesNotification;
use App\Support\StorableValue;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Persists an OK reply-fetch result for a single target: upserts the fetched
 * replies, updates polling bookkeeping (reply_fetched_at, empty-streak backoff),
 * recomputes conversation threading, raises an event for each fresh reply and
 * notifies the author.
 *
 * Shared by the per-target ({@see FetchPostTargetReplies}) and per-account
 * batched ({@see FetchAccountReplies}) fetch jobs.
 */
class ReplyPersister
{
    /**
     * The next poll asks only for replies newer than the newest one stored, or, for
     * a post with none, newer than `reply_fetched_at`. So replies are stored oldest
     * first: a run that fails part way has then stored nothing newer than what it
     * missed, and the next poll fetches that again. Already stored ones match by
     * remote id.
     *
     * A reply the database refuses (a data error, which every run would repeat) is
     * skipped and logged instead, so it cannot hold back the replies after it.
     *
     * @param  CarbonInterface|null  $fetchedAt  when the platform was asked; a reply posted after it is not in $result
     * @return list<PostTargetReply> the freshly-inserted inbound replies
     */
    public function persist(PostTarget $target, ReplyFetchResult $result, ?CarbonInterface $fetchedAt = null): array
    {
        $post = $target->post()->withoutGlobalScopes()->first();

        if ($post === null) {
            return [];
        }

        $fetchedAt ??= Date::now();
        $inserted = [];
        $oldestFirst = $result->replies;
        usort($oldestFirst, fn (FetchedReply $a, FetchedReply $b): int => $a->remoteCreatedAt <=> $b->remoteCreatedAt);

        // One read of the fetched replies already stored, so a platform that returns the
        // whole thread on every poll costs no query per reply it already has.
        $stored = new Collection;

        foreach (array_chunk(array_map(fn (FetchedReply $fetched): string => $fetched->remoteReplyId, $oldestFirst), 500) as $remoteIds) {
            $stored = $stored->merge(PostTargetReply::withoutGlobalScopes()
                ->where('post_target_id', $target->id)
                ->whereIn('remote_reply_id', $remoteIds)
                ->get());
        }

        $stored = $stored->keyBy('remote_reply_id');

        try {
            foreach ($oldestFirst as $fetched) {
                $reply = $this->store($target, $post, $fetched, $stored->get($fetched->remoteReplyId), $fetchedAt);

                if ($reply?->wasRecentlyCreated) {
                    $inserted[] = $reply;
                }
            }

            // Stamp reply_fetched_at only after the upsert loop completes, so a mid-loop
            // failure doesn't leave the target looking freshly polled. Combined with the
            // empty-streak update into one write: grow the streak when a poll comes back
            // dry (cadence backs off), reset it to the fast cadence on any fresh reply.
            $target->forceFill([
                'reply_fetched_at' => $fetchedAt,
                'reply_fetch_empty_streak' => $inserted === [] ? $target->reply_fetch_empty_streak + 1 : 0,
            ])->save();

            $this->recalculateConversations($target);
        } catch (Throwable $exception) {
            rescue(fn () => $this->recalculateConversations($target));

            throw $exception;
        } finally {
            // The next run already knows these replies, so whatever happens, this is the
            // only chance to announce them. A fault here must not replace the first one.
            rescue(fn () => $this->raiseEvents($target, $inserted));
        }

        $this->notify($target, $inserted);

        return $inserted;
    }

    /**
     * Inserts a new reply, or writes a stored one only when the platform changed it
     * (an edited text, say). A stored reply keeps its date: a replaced one would
     * otherwise move to each new fetch time. Each write runs in a savepoint when a
     * transaction is open, so a refused row does not abort it on Postgres.
     *
     * @return PostTargetReply|null null when the database refused the reply's data
     */
    private function store(PostTarget $target, Post $post, FetchedReply $fetched, ?PostTargetReply $stored, CarbonInterface $fetchedAt): ?PostTargetReply
    {
        $values = [
            'workspace_id' => $post->workspace_id,
            'platform' => $target->platform,
            'remote_cid' => $fetched->remoteCid,
            'parent_remote_id' => $fetched->parentRemoteId,
            'author_handle' => StorableValue::string($fetched->authorHandle),
            'author_name' => StorableValue::string($fetched->authorName),
            'author_avatar_url' => StorableValue::url($fetched->authorAvatarUrl),
            'text' => StorableValue::text($fetched->text),
        ];

        try {
            return PostTargetReply::withoutGlobalScopes()->withSavepointIfNeeded(function () use ($target, $fetched, $stored, $fetchedAt, $values): PostTargetReply {
                $reply = $stored ?? PostTargetReply::withoutGlobalScopes()->createOrFirst(
                    ['post_target_id' => $target->id, 'remote_reply_id' => $fetched->remoteReplyId],
                    [
                        ...$values,
                        'remote_created_at' => StorableValue::timestamp($fetched->remoteCreatedAt, $fetchedAt),
                        'fetched_at' => Date::now(),
                    ],
                );

                if (! $reply->wasRecentlyCreated && $reply->fill($values)->isDirty()) {
                    $reply->forceFill(['fetched_at' => Date::now()])->save();
                }

                return $reply;
            });
        } catch (QueryException $e) {
            if (! StorableValue::isRefusedData($e)) {
                throw $e;
            }

            // Not report(): the exception's message quotes the row, comment text included.
            Log::warning('engagement.fetch.skipped', [
                'platform' => $target->platform->value,
                'post_target_id' => $target->id,
                'remote_reply_id' => $fetched->remoteReplyId,
                'sqlstate' => StorableValue::sqlState($e),
                'driver_code' => $e->errorInfo[1] ?? null,
            ]);

            return null;
        }
    }

    private function recalculateConversations(PostTarget $target): void
    {
        $replies = PostTargetReply::withoutGlobalScopes()
            ->where('post_target_id', $target->id)
            ->get(['id', 'post_target_id', 'remote_reply_id', 'parent_remote_id', 'conversation_remote_id']);

        $byRemoteId = $replies->keyBy('remote_reply_id');
        $resolved = [];

        $conversationFor = function (PostTargetReply $reply, array $visited = []) use (&$conversationFor, &$resolved, $byRemoteId, $target): string {
            if (isset($resolved[$reply->remote_reply_id])) {
                return $resolved[$reply->remote_reply_id];
            }

            if (
                $reply->parent_remote_id === null
                || $reply->parent_remote_id === $target->remote_id
                || in_array($reply->parent_remote_id, $visited, true)
                || ! $byRemoteId->has($reply->parent_remote_id)
            ) {
                return $resolved[$reply->remote_reply_id] = $reply->remote_reply_id;
            }

            $visited[] = $reply->remote_reply_id;

            return $resolved[$reply->remote_reply_id] = $conversationFor($byRemoteId->get($reply->parent_remote_id), $visited);
        };

        $replies->each(function (PostTargetReply $reply) use ($conversationFor): void {
            $conversationRemoteId = $conversationFor($reply);

            if ($reply->conversation_remote_id === $conversationRemoteId) {
                return;
            }

            $reply->forceFill(['conversation_remote_id' => $conversationRemoteId])->saveQuietly();
        });
    }

    /**
     * The rows are read again, in one query, because threading was settled on other
     * instances of them. They share the target, so listeners don't each load it.
     *
     * @param  list<PostTargetReply>  $inserted
     */
    private function raiseEvents(PostTarget $target, array $inserted): void
    {
        foreach ((new Collection($inserted))->fresh() as $reply) {
            CommentReceived::dispatch($reply->setRelation('target', $target));
        }
    }

    /**
     * @param  list<PostTargetReply>  $inserted
     */
    private function notify(PostTarget $target, array $inserted): void
    {
        if ($inserted === []) {
            return;
        }

        $author = $target->post()->withoutGlobalScopes()->first()?->author()->first();

        $author?->notify(new NewRepliesNotification($target, count($inserted)));
    }
}
