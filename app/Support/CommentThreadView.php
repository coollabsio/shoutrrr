<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\ReplyStatus;
use App\Models\PostTargetReply;

/**
 * One comment thread in the REST/MCP thread list. `$base` is the incoming
 * comment that started the thread (its id is the thread id); the group meta
 * comes from `CommentInbox::threads()`, whose counts cover the incoming
 * comments that match the list's filters, as the web inbox counts them.
 */
final class CommentThreadView
{
    /**
     * @param  array{latest: PostTargetReply, comment_count: int, unread_count: int, responded: bool}  $groupMeta
     * @return array{id: string, post_id: ?string, post_target_id: string, connected_account_id: ?string, platform: string, latest_comment: array{id: string, author: array{handle: string, name: ?string, avatar_url: ?string}, text: string, created_at: string}, comment_count: int, unread_count: int, read: bool, archived: bool, responded: bool, capabilities: array{reply: bool, reply_media: bool, like: bool}}
     */
    public static function make(PostTargetReply $base, array $groupMeta): array
    {
        $latest = $groupMeta['latest'];
        $target = $base->target;
        $account = $target?->account;
        $platform = $target->platform ?? $base->platform;
        $canReply = $account !== null && ! $account->isDisabled();

        return [
            'id' => $base->id,
            'post_id' => $target?->post_id,
            'post_target_id' => $base->post_target_id,
            'connected_account_id' => $target?->connected_account_id,
            'platform' => $platform->value,
            'latest_comment' => [
                'id' => $latest->id,
                'author' => CommentView::author($latest),
                'text' => $latest->text,
                'created_at' => $latest->remote_created_at->toIso8601String(),
            ],
            'comment_count' => $groupMeta['comment_count'],
            'unread_count' => $groupMeta['unread_count'],
            'read' => $groupMeta['unread_count'] === 0,
            'archived' => $latest->status === ReplyStatus::Archived,
            'responded' => $groupMeta['responded'],
            'capabilities' => [
                'reply' => $canReply,
                'reply_media' => $canReply && $platform->supportsReplyMedia(),
                'like' => $account !== null && $platform->supportsReplyLikes(),
            ],
        ];
    }
}
