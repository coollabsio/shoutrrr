<?php

declare(strict_types=1);

namespace App\Services\Publishing;

use App\Enums\PostStatus;
use App\Enums\PostTargetStatus;
use App\Events\PostFinished;
use App\Models\Post;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;

class PostStatusRollup
{
    /**
     * Derive the post's status from its targets and raise PostFinished on the one
     * call that takes it out of `publishing`. $post is reloaded from the database,
     * so unsaved changes on it are lost and its loaded relations are read again.
     * A deleted post is left alone: a job or an undo that finishes after the
     * delete must not bring it back.
     */
    public function recompute(Post $post): void
    {
        $finished = DB::transaction(function () use ($post): bool {
            $post->lockRow();
            $post->refresh();
            $before = $post->status;

            if ($before === PostStatus::Deleted) {
                return false;
            }

            $this->applyTargetStatuses($post);

            return $before === PostStatus::Publishing && $post->status !== PostStatus::Publishing;
        });

        if ($finished) {
            PostFinished::dispatch($post);
        }
    }

    private function applyTargetStatuses(Post $post): void
    {
        $statuses = $post->targets()->pluck('status')
            ->map(fn (PostTargetStatus|string $value): PostTargetStatus => $value instanceof PostTargetStatus ? $value : PostTargetStatus::from($value));

        $total = $statuses->count();
        $hasInFlight = $statuses->contains(fn (PostTargetStatus $s): bool => in_array($s, [PostTargetStatus::Pending, PostTargetStatus::Publishing], true));
        $published = $statuses->filter(fn (PostTargetStatus $s): bool => $s === PostTargetStatus::Published)->count();
        $failed = $statuses->filter(fn (PostTargetStatus $s): bool => $s === PostTargetStatus::Failed)->count();
        $skipped = $statuses->filter(fn (PostTargetStatus $s): bool => $s === PostTargetStatus::Skipped)->count();

        $allPublished = $total > 0 && $published === $total;
        // Also true with no targets left, as after their accounts were disconnected.
        $noneReached = $published === 0 && ($failed + $skipped) === $total;

        $status = match (true) {
            $hasInFlight => PostStatus::Publishing,
            $allPublished => PostStatus::Published,
            $noneReached => PostStatus::Failed,
            default => PostStatus::Partial,
        };

        $post->status = $status;

        if (in_array($status, [PostStatus::Published, PostStatus::Partial], true) && $post->published_at === null) {
            $post->published_at = Date::now();
        }

        $post->save();
    }
}
