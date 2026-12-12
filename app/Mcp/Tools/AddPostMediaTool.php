<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\WorkspaceTool;
use App\Models\Post;
use App\Services\Posts\MediaStorageService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use RuntimeException;

#[Description('Attach an image (jpeg, png, webp, gif; max 8 MiB) or an MP4 video (kind "video") to the workspace media library by downloading it from a public URL. Returns the media id to use in create_post/update_post media_ids.')]
class AddPostMediaTool extends WorkspaceTool
{
    public function handle(Request $request, MediaStorageService $media): Response
    {
        $workspaceId = $this->bindWorkspace($request);
        if ($workspaceId === null) {
            return Response::error('This connection is not bound to a workspace. Reconnect and select a workspace.');
        }

        // Media is authored as part of posting; gate on the same member-level
        // ability as creating a post.
        if ($denied = $this->authorize($request, 'create', Post::class)) {
            return $denied;
        }

        $validated = $request->validate([
            'url' => ['required', 'url'],
            'alt_text' => ['nullable', 'string', 'max:1000'],
            'kind' => ['nullable', 'in:image,video'],
        ]);
        $alt = $validated['alt_text'] ?? null;

        try {
            $stored = ($validated['kind'] ?? null) === 'video'
                ? $media->storeVideoFromUrl($workspaceId, $validated['url'], $alt)
                : $media->storeFromUrl($workspaceId, $validated['url'], $alt);
        } catch (RuntimeException $e) {
            return Response::error($e->getMessage());
        }

        return Response::text(json_encode([
            'id' => $stored->id,
            'mime' => $stored->mime,
            'width' => $stored->width,
            'height' => $stored->height,
            'alt_text' => $stored->alt_text,
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'url' => $schema->string()->description('Public https URL of the image or MP4 video.')->required(),
            'alt_text' => $schema->string()->description('Accessibility alt text.'),
            'kind' => $schema->string()->enum(['image', 'video'])->description('Set to "video" for an MP4. Default "image".'),
        ];
    }
}
