<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Post;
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
