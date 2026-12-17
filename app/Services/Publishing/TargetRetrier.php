<?php

declare(strict_types=1);

namespace App\Services\Publishing;

use App\Enums\PostStatus;
use App\Enums\PostTargetStatus;
use App\Jobs\PublishPostTarget;
use App\Models\Post;
use App\Models\PostTarget;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Sends one failed or skipped target again, for the web, REST and MCP retry
 * actions. A retry that can't be queued is undone, because a post left
 * `publishing` with no job could be neither retried nor published.
 */
class TargetRetrier
{
    public function __construct(private readonly PostStatusRollup $rollup) {}

    /**
     * @return bool false, with nothing queued, when another retry or a job got to
     *              the target after the caller saw it failed or skipped
     *
     * @throws Throwable whatever kept the job from being queued, after undoing the retry.
     */
    public function retry(Post $post, PostTarget $target): bool
    {
        $otherTargets = $this->otherTargetStatuses($target);
        $postStatus = Post::withoutGlobalScopes()->whereKey($post->getKey())->firstOrFail()->status;
        $targetBefore = $target->claimForRetry();

        if ($targetBefore === null) {
            return false;
        }

        try {
            // Before the job is queued: a fast worker could otherwise settle the post
            // while it isn't `publishing` yet, and its finish would go unannounced.
            $this->rollup->recompute($post);
            PublishPostTarget::dispatch($target);
        } catch (Throwable $e) {
            // The database may be what failed, and the first fault is the one to show.
            rescue(fn () => $this->undo($post, $target, $postStatus, $targetBefore, $otherTargets));

            throw $e;
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $targetBefore
     * @param  array<string, string>  $otherTargets
     */
    private function undo(Post $post, PostTarget $target, PostStatus $postStatus, array $targetBefore, array $otherTargets): void
    {
        $finished = DB::transaction(function () use ($post, $target, $postStatus, $targetBefore, $otherTargets): bool {
            $post->lockRow();
            $undone = $target->undoReset($targetBefore);
            $row = Post::withoutGlobalScopes()->whereKey($post->getKey())->where('status', PostStatus::Publishing);

            // Gone or settled since, or a job still running will settle it.
            if (! $row->exists() || $this->hasTargetInFlight($post)) {
                return false;
            }

            // Only this retry made the post `publishing`, so take that back without announcing a finish.
            if ($undone && $postStatus !== PostStatus::Publishing && $this->otherTargetStatuses($target) === $otherTargets) {
                $row->update(['status' => $postStatus]);

                return false;
            }

            return true;
        });

        // Another target finished meanwhile, or this one ran inline: a real finish nobody else will announce.
        if ($finished) {
            $this->rollup->recompute($post);
        }
    }

    private function hasTargetInFlight(Post $post): bool
    {
        return $post->targets()->whereIn('status', [PostTargetStatus::Pending, PostTargetStatus::Publishing])->exists();
    }

    /**
     * @return array<string, string> status by target id
     */
    private function otherTargetStatuses(PostTarget $target): array
    {
        return PostTarget::query()
            ->where('post_id', $target->post_id)
            ->whereKeyNot($target->getKey())
            ->orderBy('id')
            ->toBase()
            ->pluck('status', 'id')
            ->all();
    }
}
