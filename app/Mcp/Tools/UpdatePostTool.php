<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Dto\Post\DraftData;
use App\Mcp\Tools\Concerns\WorkspaceTool;
use App\Models\Post;
use App\Services\Posts\DraftService;
use App\Services\Posts\PostStaleWriteException;
use App\Support\PostView;
use App\Support\XTaggedUsers;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;

#[Description('Update a draft post: text, destination, attached media, and per-account settings in targets (different text or media for one account, e.g. a shorter X version; thread auto-split; people tagged in X photos). Pass expected_updated_at (from get-post-tool) for optimistic concurrency; a mismatch returns a stale-write error.')]
class UpdatePostTool extends WorkspaceTool
{
    public function handle(Request $request, DraftService $drafts): Response
    {
        if ($this->bindWorkspace($request) === null) {
            return Response::error('This connection is not bound to a workspace. Reconnect and select a workspace.');
        }

        $validated = $request->validate([
            'post_id' => ['required', 'string'],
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
            'destination.kind' => ['required', Rule::in(['all', 'set', 'account'])],
            'destination.id' => ['nullable', 'string', 'required_if:destination.kind,set,account'],
            'targets' => ['array'],
            'targets.*.connected_account_id' => ['required', 'string'],
            'targets.*.auto_split' => ['boolean'],
            ...XTaggedUsers::rules(),
            'targets.*.content_override' => ['nullable', 'array'],
            'targets.*.content_override.text' => ['nullable', 'string'],
            'targets.*.content_override.media_ids' => ['array'],
            'targets.*.content_override.media_ids.*' => ['string'],
            'media_ids' => ['array'],
            'media_ids.*' => ['string'],
            'auto_repost' => ['sometimes', 'nullable', 'boolean'],
            'first_comment' => ['sometimes', 'nullable', 'string', 'max:1250'],
            'expected_updated_at' => ['nullable', 'string'],
        ]);

        $post = Post::query()->whereKey($validated['post_id'])->first();
        if ($post === null) {
            return Response::error('No post with that id exists in this workspace.');
        }

        try {
            $updated = $drafts->updateDraft($post, DraftData::fromArray($validated));
        } catch (PostStaleWriteException $e) {
            return Response::error($e->getMessage().' Re-fetch the post with get-post-tool for the current expected_updated_at, then retry.');
        }

        return Response::text(json_encode(PostView::make($updated->fresh(['targets.account', 'media'])), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'post_id' => $schema->string()->description('Id of the draft to update.')->required(),
            'base_text' => $schema->string()->description('New post body text. Use {{mention:id}} tokens for platform-specific mentions.'),
            'segments' => $schema->array()->items($schema->string())->description('The post as ordered thread parts; when given it replaces base_text.'),
            'mentions' => $schema->array()->items($schema->object([
                'id' => $schema->string()->required(),
                'label' => $schema->string()->required(),
                'handles' => $schema->object([
                    'x' => $schema->string()->nullable(),
                    'bluesky' => $schema->string()->nullable(),
                    'linkedin' => $schema->string()->nullable(),
                    'linkedin_urn' => $schema->string()->nullable(),
                ]),
            ]))->description('Mention placeholders with per-platform handles.'),
            'destination' => $schema->object([
                'kind' => $schema->string()->enum(['all', 'set', 'account'])->required(),
                'id' => $schema->string(),
            ])->description('Where to post.')->required(),
            'targets' => $schema->array()->items($schema->object([
                'connected_account_id' => $schema->string()->description('A connected account in the destination.')->required(),
                'content_override' => $schema->object([
                    'text' => $schema->string()->nullable(),
                    'media_ids' => $schema->array()->items($schema->string()),
                ])->nullable()->description('Text and media for this account only, replacing the shared base_text and media_ids; null removes the override.'),
                'auto_split' => $schema->boolean()->description('Split text over the account\'s length limit into a thread. Default true.'),
                'tagged_handles' => $schema->array()->items($schema->string())->max(10)->nullable()->description('X only: up to 10 @handles of people to tag in the post\'s photos.'),
            ]))->description('Per-account settings. Accounts you leave out keep their current settings.'),
            'media_ids' => $schema->array()->items($schema->string())->description('Ordered media ids to attach (from add-post-media-tool).'),
            'auto_repost' => $schema->boolean()->description('Per-post auto-boost override: true always reshares, false never does, omit to leave the current setting unchanged (null = each account\'s automatic performance gate).'),
            'first_comment' => $schema->string()->description('Comment posted under the post once published (LinkedIn, Facebook and Instagram only; links are not clickable on Instagram). Omit to leave unchanged, send null to remove.'),
            'expected_updated_at' => $schema->string()->description('The post updated_at you last saw, for conflict detection.'),
        ];
    }
}
