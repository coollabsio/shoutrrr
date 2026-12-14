<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Enums\PostStatus;
use App\Mcp\Schemas\PostOutputSchema;
use App\Mcp\Tools\Concerns\WorkspaceTool;
use App\Mcp\Tools\Concerns\WritesWorkspace;
use App\Models\Post;
use App\Support\UuidKey;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Description('Schedule a post for a specific future time (ISO-8601). Omit scheduled_at or pass null to un-schedule back to draft. Scheduling is refused when the post is not publishable (see check_post) or the workspace has no active subscription.')]
#[IsIdempotent]
#[IsDestructive(false)]
class SchedulePostTool extends WorkspaceTool
{
    use WritesWorkspace;

    public function handle(Request $request): Response|ResponseFactory
    {
        if ($this->bindWorkspace($request) === null) {
            return Response::error('This connection is not bound to a workspace. Reconnect and select a workspace.');
        }

        if ($denied = $this->requireWriteAccess($request)) {
            return $denied;
        }

        return $this->idempotent($request, function () use ($request): array|Response {
            $validated = $request->validate([
                'post_id' => ['required', 'string'],
                'scheduled_at' => ['nullable', 'date', 'after:now'],
            ], [
                'scheduled_at.after' => 'Choose a time in the future — a post cannot be scheduled in the past.',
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

            if (($validated['scheduled_at'] ?? null) !== null) {
                if ($refusal = $this->refuseUnpublishable($post)) {
                    return $refusal;
                }

                $post->scheduled_at = $validated['scheduled_at'];
                $post->status = PostStatus::Scheduled;
            } else {
                $post->scheduled_at = null;
                $post->status = PostStatus::Draft;
            }
            $post->save();

            return $this->postPayload($post);
        });
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'post_id' => $schema->string()->description('Id of the post to schedule.')->required(),
            'scheduled_at' => $schema->string()->description('Future ISO-8601 time, or null to un-schedule.'),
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
