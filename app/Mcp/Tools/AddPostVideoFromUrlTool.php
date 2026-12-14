<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\WorkspaceTool;
use App\Mcp\Tools\Concerns\WritesWorkspace;
use App\Models\Post;
use App\Services\Posts\MediaStorageService;
use App\Support\UuidKey;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use RuntimeException;

#[Description('Fetch an MP4 video from a public URL and store it as media. Pass post_id to attach it to that draft after its existing media; otherwise pass the returned id in media_ids on create_post or update_post. Only MP4 is accepted.')]
#[IsDestructive(false)]
#[IsOpenWorld]
class AddPostVideoFromUrlTool extends WorkspaceTool
{
    use WritesWorkspace;

    public function handle(Request $request, MediaStorageService $media): Response|ResponseFactory
    {
        $workspaceId = $this->bindWorkspace($request);
        if ($workspaceId === null) {
            return Response::error('This connection is not bound to a workspace. Reconnect and select a workspace.');
        }

        if ($denied = $this->requireWriteAccess($request)) {
            return $denied;
        }

        return $this->idempotent($request, function () use ($request, $media, $workspaceId): array|Response {
            if ($denied = $this->authorize($request, 'create', Post::class)) {
                return $denied;
            }

            $validated = $request->validate([
                'url' => ['required', 'url'],
                'post_id' => ['nullable', 'string'],
                'alt_text' => ['nullable', 'string', 'max:1000'],
            ]);

            $post = null;
            if (isset($validated['post_id'])) {
                $post = UuidKey::find(Post::query(), $validated['post_id']);
                if ($post === null) {
                    return Response::error('No post with that id exists in this workspace.');
                }
                if ($denied = $this->authorize($request, 'update', $post)) {
                    return $denied;
                }
            }

            try {
                $stored = $media->storeVideoFromUrl($workspaceId, $validated['url']);
            } catch (RuntimeException $e) {
                return Response::error($e->getMessage());
            }

            $stored->forceFill([
                'alt_text' => $validated['alt_text'] ?? $stored->alt_text,
                'post_id' => $post?->id,
                'position' => $post?->media()->count() ?? 0,
            ])->save();

            return [
                'id' => $stored->id,
                'mime' => $stored->mime,
                'width' => $stored->width,
                'height' => $stored->height,
                'duration_seconds' => $stored->duration_seconds,
                'size_bytes' => $stored->size_bytes,
                'post_id' => $stored->post_id,
            ];
        });
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'url' => $schema->string()->description('Public https URL of an MP4 file.')->required(),
            'post_id' => $schema->string()->description('Optional draft to attach the video to.'),
            'alt_text' => $schema->string()->description('Optional description of the video.'),
            'idempotency_key' => $schema->string()->description('Optional. Reuse the same key to safely retry this call; a repeat returns the original result instead of acting twice. Keys last 24 hours.'),
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->string()->required()->description('Media id, for media_ids on create_post or update_post.'),
            'mime' => $schema->string(),
            'width' => $schema->integer()->nullable(),
            'height' => $schema->integer()->nullable(),
            'duration_seconds' => $schema->number()->nullable(),
            'size_bytes' => $schema->integer()->nullable(),
            'post_id' => $schema->string()->nullable(),
        ];
    }
}
