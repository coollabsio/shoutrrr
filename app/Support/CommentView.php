<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\PostMedia;
use App\Models\PostTargetReply;

/**
 * One comment as the REST API and MCP show it. Our own replies carry their
 * send state and the media we sent; incoming comments have empty media.
 */
final class CommentView
{
    /**
     * @return array{id: string, author: array{handle: string, name: ?string, avatar_url: ?string}, text: string, created_at: string, is_ours: bool, liked: bool, read: bool, send_status: ?string, send_error: ?string, media: list<array{id: string, url: string, mime: string, alt_text: ?string}>}
     */
    public static function make(PostTargetReply $reply): array
    {
        return [
            'id' => $reply->id,
            'author' => self::author($reply),
            'text' => $reply->text,
            'created_at' => $reply->remote_created_at->toIso8601String(),
            'is_ours' => $reply->is_ours,
            'liked' => $reply->liked_at !== null,
            'read' => $reply->read_at !== null,
            'send_status' => $reply->send_status?->value,
            'send_error' => $reply->send_error,
            'media' => array_values($reply->media
                ->map(fn (PostMedia $media): array => [
                    'id' => $media->id,
                    'url' => $media->url(),
                    'mime' => $media->mime,
                    'alt_text' => $media->alt_text,
                ])
                ->all()),
        ];
    }

    /**
     * @return array{handle: string, name: ?string, avatar_url: ?string}
     */
    public static function author(PostTargetReply $reply): array
    {
        return [
            'handle' => $reply->author_handle,
            'name' => $reply->author_name,
            'avatar_url' => $reply->author_avatar_url,
        ];
    }
}
