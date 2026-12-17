<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Enums\PostStatus;
use App\Mcp\Schemas\PostOutputSchema;
use App\Mcp\Tools\Concerns\WorkspaceTool;
use App\Mcp\Tools\Concerns\WritesWorkspace;
use App\Models\Post;
use App\Models\Workspace;
use App\Services\Posts\NextSlotResolver;
use App\Support\UuidKey;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Description('Schedule a post into the next open slot of the workspace posting schedule. Refused when the post is not publishable (see check_post) or the workspace has no active subscription.')]
#[IsIdempotent]
#[IsDestructive(false)]
class QueuePostTool extends WorkspaceTool
{
    use WritesWorkspace;

    public function handle(Request $request, NextSlotResolver $resolver): Response|ResponseFactory
    {
        $workspaceId = $this->bindWorkspace($request);
        if ($workspaceId === null) {
            return Response::error('This connection is not bound to a workspace. Reconnect and select a workspace.');
        }

        if ($denied = $this->requireWriteAccess($request)) {
            return $denied;
        }

        return $this->idempotent($request, function () use ($request, $resolver, $workspaceId): array|Response {
            $validated = $request->validate(['post_id' => ['required', 'string']]);

            $post = UuidKey::find(Post::query(), $validated['post_id']);
            if ($post === null) {
                return Response::error('No post with that id exists in this workspace.');
            }

            if ($denied = $this->authorize($request, 'update', $post)) {
                return $denied;
            }

            if ($refusal = $this->refuseDeleted($post) ?? $this->refuseUnschedulable($post)) {
                return $refusal;
            }

            if ($refusal = $this->refuseUnpublishable($post)) {
                return $refusal;
            }

            $workspace = Workspace::query()->whereKey($workspaceId)->firstOrFail();
            $slot = $resolver->resolve($workspace);

            if ($slot === null) {
                return Response::error('No open posting slot available. Add posting-schedule slots first (see get_posting_schedule).');
            }

            if (! $post->schedule($slot)) {
                return Response::error(PostStatus::SCHEDULE_REFUSAL);
            }

            return $this->postPayload($post);
        });
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'post_id' => $schema->string()->description('Id of the post to queue.')->required(),
            'idempotency_key' => $schema->string()->description('Optional. Reuse the same key to safely retry this call; a repeat returns the original result instead of acting twice. Keys last 24 hours.'),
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
