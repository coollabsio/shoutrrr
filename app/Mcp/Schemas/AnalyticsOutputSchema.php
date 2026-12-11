<?php

declare(strict_types=1);

namespace App\Mcp\Schemas;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;

/**
 * Output schema fragments shared by the analytics tools. Objects stay open so
 * additive fields never break a validating client.
 */
final class AnalyticsOutputSchema
{
    public static function window(JsonSchema $schema): Type
    {
        return $schema->object([
            'from' => $schema->string(),
            'to' => $schema->string(),
            'days' => $schema->integer(),
            'timezone' => $schema->string(),
        ])->required();
    }

    public static function postItem(JsonSchema $schema): Type
    {
        return $schema->object([
            'id' => $schema->string()->required(),
            'title' => $schema->string()->nullable(),
            'published_at' => $schema->string()->nullable(),
            'engagement' => $schema->integer(),
            'targets' => $schema->array()->items(self::target($schema)),
        ]);
    }

    public static function target(JsonSchema $schema): Type
    {
        return $schema->object([
            'id' => $schema->string(),
            'connected_account_id' => $schema->string(),
            'platform' => $schema->string(),
            'likes' => $schema->integer(),
            'comments' => $schema->integer(),
            'reposts' => $schema->integer(),
            'impressions' => $schema->integer()->nullable(),
            'metrics_status' => $schema->string()->nullable(),
            'captured_at' => $schema->string()->nullable(),
        ]);
    }

    public static function days(JsonSchema $schema): Type
    {
        return $schema->integer()->description('Rolling window in days (7-365, default 90).');
    }
}
