<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\WorkspaceTool;
use App\Mcp\Tools\Concerns\WritesWorkspace;
use App\Models\Post;
use App\Services\Posts\MediaStorageService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use RuntimeException;

#[Description('Attach an image to the workspace media library by downloading it from a public URL (jpeg, png, webp, gif; max 8 MiB). Returns the media id to use in create_post/update_post media_ids.')]
#[IsDestructive(false)]
class AddPostMediaTool extends WorkspaceTool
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
            // Media is authored as part of posting; gate on the same member-level
            // ability as creating a post.
            if ($denied = $this->authorize($request, 'create', Post::class)) {
                return $denied;
            }

            $validated = $request->validate([
                'url' => ['required', 'url'],
                'alt_text' => ['nullable', 'string', 'max:1000'],
            ]);

            try {
                $stored = $media->storeFromUrl($workspaceId, $validated['url'], $validated['alt_text'] ?? null);
            } catch (RuntimeException $e) {
                return Response::error($e->getMessage());
            }

            return [
                'id' => $stored->id,
                'mime' => $stored->mime,
                'width' => $stored->width,
                'height' => $stored->height,
                'alt_text' => $stored->alt_text,
            ];
        });
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'url' => $schema->string()->description('Public https URL of the image.')->required(),
            'alt_text' => $schema->string()->description('Accessibility alt text.'),
            'idempotency_key' => $schema->string()->description('Optional. Reuse the same key to safely retry this call; a repeat returns the original result instead of acting twice. Keys last 24 hours.'),
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->string()->required(),
            'mime' => $schema->string(),
            'width' => $schema->integer()->nullable(),
            'height' => $schema->integer()->nullable(),
            'alt_text' => $schema->string()->nullable(),
        ];
    }
}
