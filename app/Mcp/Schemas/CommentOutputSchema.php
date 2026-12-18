<?php

declare(strict_types=1);

namespace App\Mcp\Schemas;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;

/**
 * Output schema fragments for the comment tools. Objects stay open so additive
 * fields never break a validating client.
 */
final class CommentOutputSchema
{
    public static function author(JsonSchema $schema): Type
    {
        return $schema->object([
            'handle' => $schema->string(),
            'name' => $schema->string()->nullable(),
            'avatar_url' => $schema->string()->nullable(),
        ]);
    }

    public static function comment(JsonSchema $schema): Type
    {
        return $schema->object([
            'id' => $schema->string()->required(),
            'author' => self::author($schema),
            'text' => $schema->string(),
            'created_at' => $schema->string(),
            'is_ours' => $schema->boolean(),
            'liked' => $schema->boolean(),
            'read' => $schema->boolean(),
            'send_status' => $schema->string()->nullable(),
            'send_error' => $schema->string()->nullable(),
            'media' => $schema->array()->items($schema->object([
                'id' => $schema->string(),
                'url' => $schema->string(),
                'mime' => $schema->string(),
                'alt_text' => $schema->string()->nullable(),
            ])),
        ]);
    }

    public static function thread(JsonSchema $schema): Type
    {
        return $schema->object([
            'id' => $schema->string()->required(),
            'post_id' => $schema->string()->nullable(),
            'post_target_id' => $schema->string(),
            'connected_account_id' => $schema->string()->nullable(),
            'platform' => $schema->string(),
            'latest_comment' => $schema->object([
                'id' => $schema->string(),
                'author' => self::author($schema),
                'text' => $schema->string(),
                'created_at' => $schema->string(),
            ]),
            'comment_count' => $schema->integer(),
            'unread_count' => $schema->integer(),
            'read' => $schema->boolean(),
            'archived' => $schema->boolean(),
            'responded' => $schema->boolean(),
            'capabilities' => $schema->object([
                'reply' => $schema->boolean(),
                'reply_media' => $schema->boolean(),
                'like' => $schema->boolean(),
            ]),
        ]);
    }

    public static function idempotencyKey(JsonSchema $schema): Type
    {
        return $schema->string()->description('Optional. Reuse the same key to safely retry this call; a repeat returns the original result instead of acting twice. Keys last 24 hours.');
    }

    /**
     * @return array<string, Type>
     */
    public static function filters(JsonSchema $schema): array
    {
        return [
            'status' => $schema->string()->description('unread, read, archived or all. Default: every thread that is not archived.'),
            'account_id' => $schema->string()->description('Limit to one connected account id.'),
            'post_id' => $schema->string()->description('Limit to comments on one post id.'),
            'platform' => $schema->string()->description('Limit to one platform, e.g. x or bluesky.'),
        ];
    }
}
