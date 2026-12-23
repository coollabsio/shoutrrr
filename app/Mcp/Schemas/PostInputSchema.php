<?php

declare(strict_types=1);

namespace App\Mcp\Schemas;

use App\Enums\PostFormat;
use App\Enums\TikTokPostMode;
use App\Enums\TikTokPrivacyLevel;
use App\Http\Requests\Post\Concerns\ValidatesTikTokOptions;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\Rule;

/**
 * The post body fields shared by create_post and update_post, declared once so
 * the two tools (and the REST endpoints they mirror) accept the same input.
 */
final class PostInputSchema
{
    use ValidatesTikTokOptions;

    /**
     * @return array<string, Type>
     */
    public static function properties(JsonSchema $schema): array
    {
        return [
            'base_text' => $schema->string()->description('The post body text. Use {{mention:id}} tokens for platform-specific mentions. Ignored when segments is sent.'),
            'segments' => $schema->array()->items($schema->string())->description('Thread parts in order. One entry is a single post; several become a thread on platforms that support threads.'),
            'mentions' => $schema->array()->items($schema->object([
                'id' => $schema->string()->required(),
                'label' => $schema->string()->required(),
                'handles' => $schema->object([
                    'x' => $schema->string(),
                    'bluesky' => $schema->string(),
                    'linkedin' => $schema->string(),
                    'linkedin_urn' => $schema->string(),
                ]),
            ]))->description('Mention placeholders with per-platform handles, referenced from text as {{mention:id}}.'),
            'destination' => $schema->object([
                'kind' => $schema->string()->enum(['all', 'set', 'account', 'accounts', 'none'])->required(),
                'id' => $schema->string()->description('Account set id (kind=set) or connected account id (kind=account).'),
                'ids' => $schema->array()->items($schema->string())->description('Connected account ids (kind=accounts).'),
            ])->description('Where to post: every enabled account (all), an account set (set), one account (account), some accounts (accounts) or none yet (none). Accounts that are turned off are skipped.')->required(),
            'targets' => $schema->array()->items($schema->object([
                'connected_account_id' => $schema->string()->required(),
                'format' => $schema->string()->enum(array_map(static fn (PostFormat $format): string => $format->value, PostFormat::cases()))->description('Per-account format. See formats in list_connected_accounts.'),
                'auto_split' => $schema->boolean()->description('Split text that is too long for this account into a thread.'),
                'tiktok' => $schema->object([
                    'post_mode' => $schema->string()->enum(array_map(static fn (TikTokPostMode $mode): string => $mode->value, TikTokPostMode::cases()))->required(),
                    'privacy_level' => $schema->string()->enum(array_map(static fn (TikTokPrivacyLevel $level): string => $level->value, TikTokPrivacyLevel::cases())),
                    'allow_comment' => $schema->boolean(),
                    'allow_duet' => $schema->boolean(),
                    'allow_stitch' => $schema->boolean(),
                    'disclose_commercial' => $schema->boolean(),
                    'brand_organic' => $schema->boolean(),
                    'branded_content' => $schema->boolean(),
                ])->description('TikTok accounts only: how the post is sent, who can view it, and the content disclosure.'),
                'content_override' => $schema->object([
                    'text' => $schema->string(),
                    'media_ids' => $schema->array()->items($schema->string()),
                ])->nullable()->description('Replace the text and media for this account only. Send null to clear an override.'),
            ]))->description('Per-account settings for accounts in the destination.'),
            'media_ids' => $schema->array()->items($schema->string())->description('Ordered media ids to attach (from add_post_media or the media upload endpoint).'),
            'auto_repost' => $schema->boolean()->description('Per-post auto-boost override: true always reshares, false never does, omit to leave the current setting unchanged (null = each account\'s automatic performance gate).'),
            'idempotency_key' => $schema->string()->description('Optional. Reuse the same key to safely retry this call; a repeat returns the original result instead of acting twice. Keys last 24 hours.'),
        ];
    }

    /**
     * Validation rules for the shared post body fields.
     *
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        return [
            'base_text' => ['present', 'nullable', 'string'],
            'segments' => ['array'],
            'segments.*' => ['string'],
            'mentions' => ['array'],
            'mentions.*.id' => ['required', 'string'],
            'mentions.*.label' => ['required', 'string'],
            'mentions.*.handles' => ['array'],
            'mentions.*.handles.x' => ['nullable', 'string'],
            'mentions.*.handles.bluesky' => ['nullable', 'string'],
            'mentions.*.handles.linkedin' => ['nullable', 'string'],
            'mentions.*.handles.linkedin_urn' => ['nullable', 'string', 'max:255'],
            'destination' => ['required', 'array'],
            'destination.kind' => ['required', Rule::in(['all', 'set', 'account', 'accounts', 'none'])],
            'destination.id' => ['exclude_unless:destination.kind,set,account', 'nullable', 'uuid', 'required_if:destination.kind,set,account'],
            'destination.ids' => ['exclude_unless:destination.kind,accounts', 'array', 'min:1', 'required_if:destination.kind,accounts'],
            'destination.ids.*' => ['uuid'],
            'targets' => ['array'],
            'targets.*.connected_account_id' => ['required', 'uuid'],
            'targets.*.auto_split' => ['boolean'],
            'targets.*.format' => ['nullable', Rule::enum(PostFormat::class)],
            ...self::tikTokOptionRules(),
            'targets.*.content_override' => ['nullable', 'array'],
            'targets.*.content_override.text' => ['nullable', 'string'],
            'targets.*.content_override.media_ids' => ['array'],
            'targets.*.content_override.media_ids.*' => ['required', 'uuid'],
            'media_ids' => ['array'],
            'media_ids.*' => ['required', 'uuid'],
            'auto_repost' => ['sometimes', 'nullable', 'boolean'],
        ];
    }
}
