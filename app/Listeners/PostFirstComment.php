<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Enums\PostFormat;
use App\Enums\PostTargetStatus;
use App\Events\PostTargetPublished;
use App\Models\PostTargetReply;
use App\Services\Engagement\EngagementConnectorRegistry;
use App\Services\Publishing\TokenManager;
use App\Support\ConnectionFailure;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class PostFirstComment implements ShouldQueue
{
    /** A retry could post the comment twice. */
    public int $tries = 1;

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

        try {
            $account = $target->account()->withoutGlobalScopes()->firstOrFail();
            $parent = (new PostTargetReply)->forceFill([
                'remote_reply_id' => $target->remote_id,
                'parent_remote_id' => $target->remote_id,
            ]);

            $result = $this->registry->for($target->platform)
                ->postReply($account, $parent, $comment, $this->tokens->fresh($account));

            $error = $result->isOk() ? null : ($result->message ?? $result->status->value);
        } catch (Throwable $e) {
            $error = ConnectionFailure::safeMessage($e);
        }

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
