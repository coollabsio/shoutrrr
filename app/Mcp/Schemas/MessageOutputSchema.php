<?php

declare(strict_types=1);

namespace App\Mcp\Schemas;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;

/**
 * Output schema fragments for the DM tools. Objects stay open so additive
 * fields never break a validating client.
 */
final class MessageOutputSchema
{
    public static function conversation(JsonSchema $schema): Type
    {
        return $schema->object([
            'id' => $schema->string()->required(),
            'connected_account_id' => $schema->string(),
            'platform' => $schema->string(),
            'counterpart' => $schema->object([
                'handle' => $schema->string()->nullable(),
                'name' => $schema->string()->nullable(),
                'avatar_url' => $schema->string()->nullable(),
            ]),
            'last_message_at' => $schema->string()->nullable(),
            'last_message_preview' => $schema->string()->nullable(),
            'unread_count' => $schema->integer(),
            'read' => $schema->boolean(),
            'archived' => $schema->boolean(),
            'can_reply_now' => $schema->boolean()->description('False once the reply window has closed or the account is disconnected or disabled.'),
            'reply_window_expires_at' => $schema->string()->nullable()->description('When the platform reply window closes (Instagram and Facebook); null where there is none.'),
            'capabilities' => $schema->object([
                'media' => $schema->boolean(),
            ]),
        ]);
    }

    public static function message(JsonSchema $schema): Type
    {
        return $schema->object([
            'id' => $schema->string()->required(),
            'direction' => $schema->string()->description('inbound or outbound.'),
            'text' => $schema->string()->nullable(),
            'attachments' => $schema->array()->items($schema->object()),
            'created_at' => $schema->string()->nullable(),
            'is_ours' => $schema->boolean(),
            'send_status' => $schema->string()->nullable(),
        ]);
    }

    public static function conversationId(JsonSchema $schema): Type
    {
        return $schema->string()->description('A conversation id from list_conversations.')->required();
    }
}
