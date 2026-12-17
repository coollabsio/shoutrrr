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
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

#[Description('Add an image (jpeg, png, webp, gif; max 8 MiB) or an MP4 video (kind "video") to the workspace media library, either downloaded from a public url or, for a file on your own computer, registered by upload_key after uploading it via get-media-upload-url-tool (a video upload also needs width, height and duration_seconds). Returns the media id to use in media_ids of create-post-tool, update-post-tool, manage-reply-tool or manage-conversation-tool.')]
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
            'url' => ['required_without:upload_key', 'prohibits:upload_key', 'url'],
            'upload_key' => ['required_without:url', 'string'],
            'alt_text' => ['nullable', 'string', 'max:1000'],
            'kind' => ['nullable', 'in:image,video'],
            'width' => ['exclude_without:upload_key', 'required_if:kind,video', 'integer', 'min:1'],
            'height' => ['exclude_without:upload_key', 'required_if:kind,video', 'integer', 'min:1'],
            'duration_seconds' => ['exclude_without:upload_key', 'required_if:kind,video', 'integer', 'min:1'],
        ]);
        $alt = $validated['alt_text'] ?? null;
        $video = ($validated['kind'] ?? null) === 'video';
        $key = $validated['upload_key'] ?? null;

        try {
            $stored = match (true) {
                $key !== null && $video => $media->storeUploadedVideo(['key' => $key, ...$validated], $workspaceId, ['workspace_id' => $workspaceId, 'via' => 'mcp']),
                $key !== null => $media->storeUploadedImage($key, $workspaceId, $alt, ['workspace_id' => $workspaceId, 'via' => 'mcp']),
                $video => $media->storeVideoFromUrl($workspaceId, $validated['url'], $alt),
                default => $media->storeFromUrl($workspaceId, $validated['url'], $alt),
            };
        } catch (RuntimeException|HttpExceptionInterface $e) {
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
            'url' => $schema->string()->description('Public https URL of the image or MP4 video.'),
            'upload_key' => $schema->string()->description('Instead of url: the key from get-media-upload-url-tool, after the file was PUT to its url.'),
            'alt_text' => $schema->string()->description('Accessibility alt text.'),
            'kind' => $schema->string()->enum(['image', 'video'])->description('Set to "video" for an MP4. Default "image".'),
            'width' => $schema->integer()->min(1)->description('Video upload only: width in pixels.'),
            'height' => $schema->integer()->min(1)->description('Video upload only: height in pixels.'),
            'duration_seconds' => $schema->integer()->min(1)->description('Video upload only: length in whole seconds, rounded up.'),
        ];
    }
}
