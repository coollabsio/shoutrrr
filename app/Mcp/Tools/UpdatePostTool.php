<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Dto\Post\DraftData;
use App\Mcp\Tools\Concerns\WorkspaceTool;
use App\Mcp\Tools\Concerns\WritesWorkspace;
use App\Models\Post;
use App\Services\Posts\DraftService;
use App\Services\Posts\PostStaleWriteException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;

#[Description('Update a draft post: text, destination, per-account overrides, and attached media. Pass expected_updated_at (from get_post) for optimistic concurrency; a mismatch returns a stale-write error.')]
class UpdatePostTool extends WorkspaceTool
{
    use WritesWorkspace;

    public function handle(Request $request, DraftService $drafts): Response|ResponseFactory
    {
        if ($this->bindWorkspace($request) === null) {
            return Response::error('This connection is not bound to a workspace. Reconnect and select a workspace.');
        }

        if ($denied = $this->requireWriteAccess($request)) {
            return $denied;
        }

        return $this->idempotent($request, function () use ($request, $drafts): array|Response {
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
                'targets.*.content_override' => ['nullable', 'array'],
                'targets.*.content_override.text' => ['nullable', 'string'],
                'targets.*.content_override.media_ids' => ['array'],
                'targets.*.content_override.media_ids.*' => ['string'],
                'media_ids' => ['array'],
                'media_ids.*' => ['string'],
                'auto_repost' => ['sometimes', 'nullable', 'boolean'],
                'expected_updated_at' => ['nullable', 'string'],
            ]);

            $post = Post::query()->whereKey($validated['post_id'])->first();
            if ($post === null) {
                return Response::error('No post with that id exists in this workspace.');
            }

            try {
                $updated = $drafts->updateDraft($post, DraftData::fromArray($validated));
            } catch (PostStaleWriteException $e) {
                return Response::error($e->getMessage().' Re-fetch the post with get_post for the current expected_updated_at, then retry.');
            }

            return $this->postPayload($updated);
        });
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'post_id' => $schema->string()->description('Id of the draft to update.')->required(),
            'base_text' => $schema->string()->description('New post body text. Use {{mention:id}} tokens for platform-specific mentions.'),
            'mentions' => $schema->array()->description('Mention placeholders with per-platform handles.'),
            'destination' => $schema->object([
                'kind' => $schema->string()->enum(['all', 'set', 'account'])->required(),
                'id' => $schema->string(),
            ])->description('Where to post.')->required(),
            'media_ids' => $schema->array()->description('Ordered media ids to attach (from add_post_media).'),
            'auto_repost' => $schema->boolean()->description('Per-post auto-boost override: true always reshares, false never does, omit to leave the current setting unchanged (null = each account\'s automatic performance gate).'),
            'expected_updated_at' => $schema->string()->description('The post updated_at you last saw, for conflict detection.'),
            'idempotency_key' => $schema->string()->description('Optional. Reuse the same key to safely retry this call; a repeat returns the original result instead of acting twice. Keys last 24 hours.'),
        ];
    }
}
