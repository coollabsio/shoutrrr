<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Enums\MessageDirection;
use App\Enums\Platform;
use App\Enums\PostStatus;
use App\Enums\WebhookEvent;
use App\Events\CommentReceived;
use App\Events\ConnectedAccountNeedsAttention;
use App\Events\DirectMessageReceived;
use App\Events\PostFinished;
use App\Events\PostMissed;
use App\Models\ConnectedAccount;
use App\Models\Post;
use App\Models\PostTargetReply;
use App\Services\Webhooks\WebhookDispatcher;
use App\Support\WebhookPayload;
use Illuminate\Support\Str;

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

    public function handleCommentReceived(CommentReceived $event): void
    {
        rescue(function () use ($event): void {
            $comment = $event->comment;

            if ($this->isOurComment($comment)) {
                return;
            }

            app(WebhookDispatcher::class)->dispatch(
                WebhookEvent::CommentReceived,
                $comment->workspace_id,
                fn (): array => WebhookPayload::comment($comment),
                $comment->remote_created_at,
            );
        });
    }

    public function handleDirectMessageReceived(DirectMessageReceived $event): void
    {
        rescue(function () use ($event): void {
            $message = $event->message;

            if ($message->direction !== MessageDirection::Inbound) {
                return;
            }

            // A first import brings the conversation's history along; only its last day is news.
            if ($event->newConversation && ! $message->remote_created_at?->greaterThanOrEqualTo(now()->subDay())) {
                return;
            }

            app(WebhookDispatcher::class)->dispatch(
                WebhookEvent::MessageReceived,
                $message->workspace_id,
                fn (): array => WebhookPayload::message($message),
                $message->remote_created_at,
            );
        });
    }

    public function handleConnectedAccountNeedsAttention(ConnectedAccountNeedsAttention $event): void
    {
        rescue(fn () => app(WebhookDispatcher::class)->dispatch(
            WebhookEvent::AccountNeedsAttention,
            $event->account->workspace_id,
            fn (): array => WebhookPayload::account($event->account),
        ));
    }

    /**
     * Platforms also list the account's own comments, such as the later parts of a
     * thread. `is_ours` only marks the replies sent from here.
     */
    private function isOurComment(PostTargetReply $comment): bool
    {
        $target = $comment->target;

        if ($comment->is_ours || in_array($comment->remote_reply_id, $target->remote_ids ?? [], true)) {
            return true;
        }

        // Comments of one import share their target, so this loads the account once.
        $target?->loadMissing(['account' => fn ($query) => $query->withoutGlobalScopes()]);
        $account = $target?->account;

        return $account !== null && $this->isAuthor($account, $comment);
    }

    /** Facebook gives an author's name and nothing else. */
    private function isAuthor(ConnectedAccount $account, PostTargetReply $comment): bool
    {
        [$author, $own] = $comment->platform === Platform::Facebook
            ? [(string) $comment->author_name, (string) $account->display_name]
            : [$this->bareHandle($comment->author_handle), $this->bareHandle($account->handle)];

        return $author !== '' && $author === $own;
    }

    private function bareHandle(string $handle): string
    {
        return Str::lower(Str::ltrim($handle, '@'));
    }

    private function dispatchPost(WebhookEvent $type, Post $post): void
    {
        app(WebhookDispatcher::class)->dispatch($type, $post->workspace_id, fn (): array => WebhookPayload::post($post));
    }
}
