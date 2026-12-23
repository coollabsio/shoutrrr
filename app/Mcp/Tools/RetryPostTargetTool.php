<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Schemas\PostOutputSchema;
use App\Mcp\Tools\Concerns\WorkspaceTool;
use App\Mcp\Tools\Concerns\WritesWorkspace;
use App\Models\Post;
use App\Models\PostTarget;
use App\Services\Publishing\TargetRetrier;
use App\Support\UuidKey;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Description('Retry a failed or skipped publish target. Outward-facing (re-attempts a live post). Requires confirm=true.')]
#[IsOpenWorld]
#[IsDestructive(false)]
class RetryPostTargetTool extends WorkspaceTool
{
    use WritesWorkspace;

    public function handle(Request $request, TargetRetrier $retrier): Response|ResponseFactory
    {
        if ($this->bindWorkspace($request) === null) {
            return Response::error('This connection is not bound to a workspace. Reconnect and select a workspace.');
        }

        if ($denied = $this->requireWriteAccess($request)) {
            return $denied;
        }

        return $this->idempotent($request, function () use ($request, $retrier): array|Response {
            $validated = $request->validate([
                'post_id' => ['required', 'string'],
                'target_id' => ['required', 'string'],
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

            // Scope the target to this post (and thus this workspace).
            $target = UuidKey::find(PostTarget::query()->where('post_id', $post->id), $validated['target_id']);
            if ($target === null) {
                return Response::error('No such target on that post.');
            }

            if (! $target->status->isRetryable()) {
                return Response::error('Only failed or skipped targets can be retried.');
            }

            if ($unconfirmed = $this->requireConfirmation($request, 'This will re-attempt publishing to the connected account.')) {
                return $unconfirmed;
            }

            if (! $retrier->retry($post, $target)) {
                // Another retry or a job got to it since it was read above.
                return Response::error('Only failed or skipped targets can be retried.');
            }

            return [
                'status' => 'queued',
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
            'post_id' => $schema->string()->description('Post id.')->required(),
            'target_id' => $schema->string()->description('Failed or skipped target id.')->required(),
            'confirm' => $schema->boolean()->description('Must be true to retry.'),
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
            'post' => $schema->object(PostOutputSchema::properties($schema)),
        ];
    }
}
