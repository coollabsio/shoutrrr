<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\ConnectedAccount;
use App\Models\DirectMessage;
use App\Models\Post;
use App\Models\PostTargetReply;
use Illuminate\Support\Arr;

/**
 * The `data` of each webhook event: the same views REST returns, minus media links.
 */
final class WebhookPayload
{
    /**
     * @return array<string, mixed>
     */
    public static function post(Post $post): array
    {
        // Load onto a copy, so the caller's model keeps its relations. The post row itself is
        // not read again: its status has to match the event even if a retry has started since.
        $view = PostView::make($post->withoutRelations()->load(['targets.account', 'targets.placements', 'media']));

        return [...$view, 'media' => self::withoutLinks($view['media'])];
    }

    /**
     * `thread_id` is the id of the comment that opened the thread, which the comment
     * endpoints accept.
     *
     * @return array<string, mixed>
     */
    public static function comment(PostTargetReply $comment): array
    {
        $view = CommentView::make($comment);

        $openerId = $comment->conversation_remote_id === $comment->remote_reply_id ? null : PostTargetReply::withoutGlobalScopes()
            ->where('post_target_id', $comment->post_target_id)
            ->where('remote_reply_id', $comment->conversation_remote_id)
            ->value('id');

        return [
            ...$view,
            'media' => self::withoutLinks($view['media']),
            'thread_id' => $openerId ?? $comment->id,
            'post_id' => $comment->target?->post_id,
            'post_target_id' => $comment->post_target_id,
            'connected_account_id' => $comment->target?->connected_account_id,
            'platform' => $comment->platform->value,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function message(DirectMessage $message): array
    {
        $view = DirectMessageView::make($message);
        $conversation = $message->conversation()->withoutGlobalScopes()->firstOrFail();

        return [
            ...$view,
            // Received attachments are stored as the platform sent them, so only known fields go out.
            'attachments' => array_map(
                static fn (array $item): array => Arr::only($item, ['id', 'kind', 'type', 'mime', 'alt_text']),
                $view['attachments'],
            ),
            'conversation_id' => $message->conversation_id,
            'connected_account_id' => $conversation->connected_account_id,
            'platform' => $conversation->platform->value,
            'counterpart' => ConversationView::counterpart($conversation),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function account(ConnectedAccount $account): array
    {
        return [...ConnectedAccountView::make($account), 'reason' => $account->refresh_failure_reason];
    }

    /**
     * Media links expire or are relative to our host, so a stored body must not
     * carry them. Receivers fetch fresh ones from the API by id.
     *
     * @param  list<array<string, mixed>>  $media
     * @return list<array<string, mixed>>
     */
    public static function withoutLinks(array $media): array
    {
        return array_map(
            static fn (array $item): array => Arr::except($item, ['url', 'source_url', 'edit_url', 'source_edit_url']),
            $media,
        );
    }
}
