<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\PostStatus;
use App\Events\PostMissed;
use App\Models\Post;
use App\Services\Publishing\PublishDispatcher;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Date;

class DispatchDuePosts extends Command
{
    protected $signature = 'posts:dispatch-due';

    protected $description = 'Claim due scheduled posts and dispatch their per-target publish jobs.';

    public function handle(PublishDispatcher $dispatcher): int
    {
        $now = Date::now();
        $cutoff = $now->copy()->subMinutes((int) config('posts.missed_after_minutes'));

        // Posts overdue beyond the staleness window are never published late; mark
        // them missed one by one, so that only the run that wins a post announces it.
        $missedIds = Post::query()
            ->withoutGlobalScopes()
            ->where('status', PostStatus::Scheduled->value)
            ->where('scheduled_at', '<', $cutoff)
            ->pluck('id')
            ->all();

        foreach ($missedIds as $id) {
            if (! $this->claim($id, PostStatus::Missed, '<', $cutoff)) {
                continue;
            }

            $post = Post::query()->withoutGlobalScopes()->where('id', $id)->first();

            if ($post !== null) {
                PostMissed::dispatch($post);
            }
        }

        // Catch-up: claim posts due now and overdue by no more than the window.
        $candidateIds = Post::query()
            ->withoutGlobalScopes()
            ->where('status', PostStatus::Scheduled->value)
            ->whereBetween('scheduled_at', [$cutoff, $now])
            ->pluck('id')
            ->all();

        if ($candidateIds === []) {
            return self::SUCCESS;
        }

        foreach ($candidateIds as $id) {
            // We fan out ONLY for the posts this run claimed, never picking up another
            // run's already-claimed rows.
            if (! $this->claim($id, PostStatus::Publishing, '<=', $now)) {
                continue;
            }

            $post = Post::query()->withoutGlobalScopes()->where('id', $id)->firstOrFail();
            $dispatcher->dispatchForPost($post);
        }

        return self::SUCCESS;
    }

    /**
     * Per-row atomic claim: the conditional update flips the row only while it is
     * still `scheduled`, so it returns true only for the run that won it. The time
     * is checked again too, because the post may have been moved since it was read.
     */
    private function claim(string $id, PostStatus $status, string $operator, CarbonInterface $time): bool
    {
        return Post::query()
            ->withoutGlobalScopes()
            ->where('id', $id)
            ->where('status', PostStatus::Scheduled->value)
            ->where('scheduled_at', $operator, $time)
            ->update(['status' => $status->value]) === 1;
    }
}
