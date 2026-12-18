<?php

declare(strict_types=1);

namespace App\Mcp\Schemas;

use App\Support\PostListItem;
use App\Support\PostView;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\ObjectType;
use Illuminate\JsonSchema\Types\Type;

/**
 * Output schemas for post-shaped tool results, declared once. Single-post tools
 * return {@see properties()} ({@see PostView::withReadiness()});
 * list and calendar tools wrap {@see listItem()}
 * ({@see PostListItem::make()}).
 *
 * Only fields with a stable type are declared; objects stay open so additive
 * fields never break a client that validates against the schema.
 */
final class PostOutputSchema
{
    /**
     * @return array<string, Type>
     */
    public static function properties(JsonSchema $schema): array
    {
        return [
            'id' => $schema->string()->required(),
            'base_text' => $schema->string()->nullable(),
            'segments' => $schema->array()->items($schema->string())->description('Thread parts in order.'),
            'mentions' => $schema->array(),
            'status' => $schema->string()->description('draft, scheduled, publishing, published, partial, failed, missed or deleted.'),
            'scheduled_at' => $schema->string()->nullable(),
            'auto_repost' => $schema->boolean()->nullable(),
            'skip_sync' => $schema->boolean()->nullable(),
            'published_at' => $schema->string()->nullable(),
            'updated_at' => $schema->string()->description('Pass back as expected_updated_at to update_post for conflict detection.'),
            'destination' => $schema->object([
                'kind' => $schema->string(),
                'id' => $schema->string()->nullable(),
                'ids' => $schema->array()->items($schema->string()),
            ]),
            'targets' => $schema->array()->items($schema->object([
                'id' => $schema->string(),
                'connected_account_id' => $schema->string(),
                'platform' => $schema->string(),
                'handle' => $schema->string()->nullable(),
                'display_name' => $schema->string()->nullable(),
                'sections' => $schema->array(),
                'auto_split' => $schema->boolean()->nullable(),
                'format' => $schema->string(),
                'status' => $schema->string(),
                'error_kind' => $schema->string()->nullable(),
                'error_message' => $schema->string()->nullable(),
                'attempts' => $schema->integer()->nullable(),
                'remote_id' => $schema->string()->nullable(),
                'url' => $schema->string()->nullable()->description('Public link to the post. Null until published, and on platforms we cannot build a link for.'),
                'issues' => $schema->array(),
            ]))->description('One entry per account the post goes to.'),
            'media' => $schema->array()->items($schema->object([
                'id' => $schema->string(),
                'url' => $schema->string()->nullable(),
                'mime' => $schema->string()->nullable(),
                'alt_text' => $schema->string()->nullable(),
            ])),
            'segment_breaks' => $schema->array(),
            'placements' => $schema->array(),
            'readiness' => self::readiness($schema),
        ];
    }

    /**
     * The readiness block shared by post results and check_post.
     */
    public static function readiness(JsonSchema $schema): ObjectType
    {
        return $schema->object([
            'publishable' => $schema->boolean()->required(),
            'issues' => $schema->array()->items($schema->string()),
            'blocked' => $schema->array()->items($schema->object([
                'connected_account_id' => $schema->string(),
                'handle' => $schema->string()->nullable(),
                'platform' => $schema->string(),
                'issues' => $schema->array()->items($schema->string()),
                'message' => $schema->string(),
            ])),
        ])->description('Whether the post can publish now, and which accounts block it and why.');
    }

    /**
     * A post as it appears in lists and the calendar.
     */
    public static function listItem(JsonSchema $schema): ObjectType
    {
        return $schema->object([
            'id' => $schema->string()->required(),
            'base_text' => $schema->string()->nullable(),
            'status' => $schema->string(),
            'author' => $schema->string()->nullable(),
            'target_count' => $schema->integer(),
            'media_count' => $schema->integer(),
            'updated_at' => $schema->string(),
            'scheduled_at' => $schema->string()->nullable(),
            'published_at' => $schema->string()->nullable(),
            'platforms' => $schema->array()->items($schema->string()),
            'targets' => $schema->array()->items($schema->object([
                'id' => $schema->string(),
                'platform' => $schema->string(),
                'status' => $schema->string(),
                'error_kind' => $schema->string()->nullable(),
                'error_message' => $schema->string()->nullable(),
                'attempts' => $schema->integer()->nullable(),
            ])),
        ]);
    }
}
