<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\DirectMessage;

/**
 * One direct message as the REST API and MCP show it: the web inbox's
 * MessageListItem without the platform's remote id.
 */
final class DirectMessageView
{
    /**
     * @return array{id: string, direction: string, text: ?string, attachments: list<array<string, mixed>>, created_at: ?string, is_ours: bool, send_status: ?string}
     */
    public static function make(DirectMessage $message): array
    {
        return [
            'id' => $message->id,
            'direction' => $message->direction->value,
            'text' => $message->text,
            'attachments' => MessageListItem::attachments($message),
            'created_at' => $message->remote_created_at?->toIso8601String(),
            'is_ours' => $message->is_ours,
            'send_status' => $message->send_status?->value,
        ];
    }
}
