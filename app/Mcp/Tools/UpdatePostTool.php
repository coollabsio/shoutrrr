<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Dto\Post\DraftData;
use App\Mcp\Schemas\PostInputSchema;
use App\Mcp\Schemas\PostOutputSchema;
use App\Mcp\Tools\Concerns\WorkspaceTool;
use App\Mcp\Tools\Concerns\WritesWorkspace;
use App\Models\Post;
use App\Services\Posts\DraftService;
use App\Services\Posts\PostNotEditableException;
use App\Services\Posts\PostStaleWriteException;
use App\Support\PostFormatGuard;
use App\Support\UuidKey;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Description('Update a draft or scheduled post (posts that are publishing or were sent cannot be edited): text, destination, per-account overrides, and attached media. Pass expected_updated_at (from get_post) for optimistic concurrency; a mismatch returns a stale-write error.')]
#[IsIdempotent]
#[IsDestructive(false)]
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
                ...PostInputSchema::rules(),
                'expected_updated_at' => ['nullable', 'string'],
            ]);

            PostFormatGuard::ensureSupported($validated['targets'] ?? []);

            $post = UuidKey::find(Post::query(), $validated['post_id']);
            if ($post === null) {
                return Response::error('No post with that id exists in this workspace.');
            }

            if ($denied = $this->authorize($request, 'update', $post)) {
                return $denied;
            }

            try {
                $updated = $drafts->updateDraft($post, DraftData::fromArray($validated));
            } catch (PostNotEditableException $e) {
                return Response::error($e->getMessage().' Use create_post to start a new draft instead.');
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
            ...PostInputSchema::properties($schema),
            'expected_updated_at' => $schema->string()->description('The post updated_at you last saw, for conflict detection.'),
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return PostOutputSchema::properties($schema);
    }
}
