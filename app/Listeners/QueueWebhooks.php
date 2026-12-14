<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Enums\PostStatus;
use App\Enums\WebhookEvent;
use App\Events\PostFinished;
use App\Events\PostMissed;
use App\Models\Post;
use App\Services\Webhooks\WebhookDispatcher;
use App\Support\WebhookPayload;

/**
 * Turns app events into webhook deliveries. It runs inside the code that raised
 * the event, so that the body shows that moment, and must never break it: every
 * fault is reported and swallowed. The dispatcher is resolved inside the guard
 * because a constructor dependency that can't be built would throw outside it.
 */
class QueueWebhooks
{
    public function handlePostFinished(PostFinished $event): void
    {
        rescue(function () use ($event): void {
            $type = match ($event->post->status) {
                PostStatus::Published => WebhookEvent::PostPublished,
                PostStatus::Partial => WebhookEvent::PostPartiallyPublished,
                PostStatus::Failed => WebhookEvent::PostFailed,
                default => null,
            };

            if ($type !== null) {
                $this->dispatchPost($type, $event->post);
            }
        });
    }

    public function handlePostMissed(PostMissed $event): void
    {
        rescue(fn () => $this->dispatchPost(WebhookEvent::PostMissed, $event->post));
    }

    private function dispatchPost(WebhookEvent $type, Post $post): void
    {
        app(WebhookDispatcher::class)->dispatch($type, $post->workspace_id, fn (): array => WebhookPayload::post($post));
    }
}
