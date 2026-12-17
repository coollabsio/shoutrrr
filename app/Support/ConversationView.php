<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Conversation;

/**
 * One DM conversation as the REST API and MCP show it.
 *
 * `can_reply_now` is true when a message could go out now: the platform's
 * reply window (Meta's 24 hours) is open and the account is still connected
 * and enabled. `capabilities.media` adds whether the platform takes DM
 * attachments at all.
 */
final class ConversationView
{
    /**
     * @return array{id: string, connected_account_id: string, platform: string, counterpart: array{handle: ?string, name: ?string, avatar_url: ?string}, last_message_at: ?string, last_message_preview: ?string, unread_count: int, read: bool, archived: bool, can_reply_now: bool, reply_window_expires_at: ?string, capabilities: array{media: bool}}
     */
    public static function make(Conversation $conversation): array
    {
        $account = $conversation->account;
        $canSend = $account !== null && ! $account->isDisabled();
        $canReplyNow = $canSend && $conversation->canReplyNow();

        return [
            'id' => $conversation->id,
            'connected_account_id' => $conversation->connected_account_id,
            'platform' => $conversation->platform->value,
            'counterpart' => self::counterpart($conversation),
            'last_message_at' => $conversation->last_message_at?->toIso8601String(),
            'last_message_preview' => $conversation->last_message_preview,
            'unread_count' => $conversation->unread_count,
            'read' => $conversation->unread_count === 0,
            'archived' => $conversation->archived_at !== null,
            'can_reply_now' => $canReplyNow,
            'reply_window_expires_at' => $conversation->messaging_window_expires_at?->toIso8601String(),
            'capabilities' => [
                'media' => $canReplyNow && $conversation->platform->supportsDirectMessageMedia(),
            ],
        ];
    }

    /**
     * @return array{handle: ?string, name: ?string, avatar_url: ?string}
     */
    public static function counterpart(Conversation $conversation): array
    {
        return [
            'handle' => $conversation->counterpart_handle,
            'name' => $conversation->counterpart_name,
            'avatar_url' => $conversation->counterpart_avatar_url,
        ];
    }
}
