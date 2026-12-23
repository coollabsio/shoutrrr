<?php

declare(strict_types=1);

namespace App\Services\Posts;

use App\Enums\PostStatus;
use App\Enums\PostTargetStatus;
use App\Jobs\DeletePostTarget;
use App\Models\Post;
use App\Models\PostTarget;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Deletes a post the same way from the web, REST and MCP. A post that never went
 * out is removed. One that is publishing or was sent is kept as `deleted`, and its
 * copies are removed from the accounts that have them, so none is left behind.
 */
class PostDeleter
{
    /**
     * Whether deleting the post has to remove copies from connected accounts.
     */
    public function needsRemoteCleanup(Post $post): bool
    {
        return in_array($post->status, [
            PostStatus::Publishing, PostStatus::Published, PostStatus::Partial, PostStatus::Failed,
        ], true);
    }

    /**
     * Delete the post. Returns whether copies on connected accounts are being removed.
     */
    public function delete(Post $post): bool
    {
        if (! $this->needsRemoteCleanup($post)) {
            $post->delete();

            return false;
        }

        $post->loadMissing('targets');

        /** @var Collection<int, PostTarget> $targetsToDelete */
        $targetsToDelete = DB::transaction(function () use ($post): Collection {
            [$live, $notSent] = $post->targets->partition(fn (PostTarget $target): bool => $this->hasRemotePosts($target));

            $live->each(fn (PostTarget $target) => $target->forceFill([
                'status' => PostTargetStatus::Deleting->value,
                'next_attempt_at' => null,
            ])->save());

            $notSent->each(fn (PostTarget $target) => $target->forceFill([
                'status' => PostTargetStatus::Deleted->value,
                'next_attempt_at' => null,
            ])->save());

            $post->forceFill([
                'status' => PostStatus::Deleted->value,
                'deleted_at' => now(),
            ])->save();

            return $live->values();
        });

        $targetsToDelete->each(fn (PostTarget $target) => DeletePostTarget::dispatch($target));

        return true;
    }

    private function hasRemotePosts(PostTarget $target): bool
    {
        return $target->remote_id !== null || ($target->remote_ids ?? []) !== [];
    }
}
