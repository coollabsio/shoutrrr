<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Enums\PostStatus;
use App\Mcp\Schemas\PostOutputSchema;
use App\Mcp\Tools\Concerns\WorkspaceTool;
use App\Mcp\Tools\Concerns\WritesWorkspace;
use App\Models\Post;
use App\Services\Publishing\PublishDispatcher;
use App\Support\UuidKey;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Description('Publish a post to its connected accounts immediately. Irreversible and outward-facing. Requires confirm=true. Publishing is asynchronous — poll get_post for per-target results.')]
#[IsOpenWorld]
#[IsDestructive(false)]
class PublishPostTool extends WorkspaceTool
{
    use WritesWorkspace;

    public function handle(Request $request, PublishDispatcher $dispatcher): Response|ResponseFactory
    {
        if ($this->bindWorkspace($request) === null) {
            return Response::error('This connection is not bound to a workspace. Reconnect and select a workspace.');
        }

        if ($denied = $this->requireWriteAccess($request)) {
            return $denied;
        }

        return $this->idempotent($request, function () use ($request, $dispatcher): array|Response {
            $validated = $request->validate([
                'post_id' => ['required', 'string'],
                'confirm' => ['boolean'],
            ]);

            $post = UuidKey::find(Post::query(), $validated['post_id']);
            if ($post === null) {
                return Response::error('No post with that id exists in this workspace.');
            }

            if ($denied = $this->authorize($request, 'update', $post)) {
                return $denied;
            }

            if ($refusal = $this->refuseDeleted($post)) {
                return $refusal;
            }

            if ($unconfirmed = $this->requireConfirmation($request, 'This will publicly publish the post to its connected accounts now.')) {
                return $unconfirmed;
            }

            if (in_array($post->status, [PostStatus::Publishing, PostStatus::Published], true)) {
                return Response::error('This post is already publishing or published.');
            }

            if ($post->targets()->exists() && ! $dispatcher->hasTargetsToSend($post)) {
                return Response::error(PublishDispatcher::NOTHING_TO_SEND);
            }

            if ($refusal = $this->refuseUnpublishable($post)) {
                return $refusal;
            }

            if (! $post->claimForPublishing()) {
                // Another call published or deleted it since it was read above; a deleted draft is gone for good.
                return $this->refuseDeleted($post->fresh() ?? $post->forceFill(['status' => PostStatus::Deleted])) ?? Response::error('This post is already publishing or published.');
            }

            $dispatcher->dispatchForPost($post);

            return [
                'status' => 'queued',
                'message' => 'Publishing started. Poll get_post for per-target status.',
                'post' => $this->postPayload($post),
            ];
        });
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'post_id' => $schema->string()->description('Id of the post to publish.')->required(),
            'confirm' => $schema->boolean()->description('Must be true to actually publish.'),
            'idempotency_key' => $schema->string()->description('Optional. Reuse the same key to safely retry this call; a repeat returns the original result instead of acting twice. Keys last 24 hours.'),
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'status' => $schema->string()->required(),
            'message' => $schema->string(),
            'post' => $schema->object(PostOutputSchema::properties($schema)),
        ];
    }
}
