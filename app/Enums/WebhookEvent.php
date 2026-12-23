<?php

declare(strict_types=1);

namespace App\Enums;

enum WebhookEvent: string
{
    case PostPublished = 'post.published';
    case PostPartiallyPublished = 'post.partially_published';
    case PostFailed = 'post.failed';
    case PostMissed = 'post.missed';
    case CommentReceived = 'comment.received';
    case MessageReceived = 'message.received';
    case AccountNeedsAttention = 'account.needs_attention';
    case Test = 'webhook.test';

    public function label(): string
    {
        return match ($this) {
            self::PostPublished => 'Post published',
            self::PostPartiallyPublished => 'Post partially published',
            self::PostFailed => 'Post failed',
            self::PostMissed => 'Post missed',
            self::CommentReceived => 'Comment received',
            self::MessageReceived => 'Message received',
            self::AccountNeedsAttention => 'Account needs attention',
            self::Test => 'Test',
        };
    }

    /**
     * Events a webhook can subscribe to: every one except the test event.
     *
     * @return list<self>
     */
    public static function subscribable(): array
    {
        $events = [];

        foreach (self::cases() as $event) {
            if ($event !== self::Test) {
                $events[] = $event;
            }
        }

        return $events;
    }
}
