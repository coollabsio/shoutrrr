<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Enums\PostFormat;
use App\Enums\PostTargetStatus;
use App\Events\PostTargetPublished;
use App\Jobs\SendReply;
use App\Models\PostTargetReply;
use App\Services\Engagement\Contracts\PublishesReplyContainers;
use App\Services\Engagement\EngagementConnectorRegistry;
use App\Services\Publishing\TokenManager;
use App\Support\ConnectionFailure;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class PostFirstComment implements ShouldQueue
{
    use InteractsWithQueue;

    /** Only the wait for a processing comment retries; see handle(). */
    public int $tries = SendReply::MAX_CONTAINER_CHECKS + 1;

    /** LinkedIn can 404 a comment on a post it has only just created. */
    public int $delay = 10;

    public function __construct(
        private readonly EngagementConnectorRegistry $registry,
        private readonly TokenManager $tokens,
    ) {}

    public function handle(PostTargetPublished $event): void
    {
        $target = $event->target->fresh();
        $comment = trim((string) $target?->post()->withoutGlobalScopes()->first()?->first_comment);

        if ($comment === ''
            || $target->status !== PostTargetStatus::Published
            || $target->remote_id === null
            || $target->format === PostFormat::Story
            || ! $target->platform->supportsFirstComment()) {
            return;
        }

        $key = "first-comment-container:{$target->id}";
        $containerId = Cache::get($key);

        // A later attempt with nothing waiting to be published could post the comment twice.
        if ($containerId === null && $this->attempts() > 1) {
            return;
        }

        try {
            $account = $target->account()->withoutGlobalScopes()->firstOrFail();
            $parent = (new PostTargetReply)->forceFill([
                'remote_reply_id' => $target->remote_id,
                'parent_remote_id' => $target->remote_id,
            ]);

            $connector = $this->registry->for($target->platform);
            $credentials = $this->tokens->fresh($account);
            $result = $containerId !== null && $connector instanceof PublishesReplyContainers
                ? $connector->publishContainer($account, $containerId, $credentials)
                : $connector->postReply($account, $parent, $comment, $credentials);

            if ($result->processingContainerId !== null && $this->attempts() <= SendReply::MAX_CONTAINER_CHECKS) {
                Cache::put($key, $result->processingContainerId, now()->addMinutes(10));
                $this->release(SendReply::CONTAINER_CHECK_DELAY_SECONDS);

                return;
            }

            $error = $result->isOk() ? null : ($result->message ?? $result->status->value);
        } catch (Throwable $e) {
            $error = ConnectionFailure::safeMessage($e);
        }

        Cache::forget($key);

        if ($error === null) {
            return;
        }

        Log::warning('First comment failed', [
            'post_target_id' => $target->id,
            'platform' => $target->platform->value,
            'error' => $error,
        ]);

        $target->forceFill([
            'error_message' => Str::limit("Published, but the first comment failed: {$error}", 1000),
        ])->save();
    }
}
