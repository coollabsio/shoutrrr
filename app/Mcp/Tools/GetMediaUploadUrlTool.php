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

#[Description('Step 1 of uploading a file from your own computer: returns a signed url (valid 15 minutes), the headers to send and a key. HTTP PUT the raw file bytes to url with those headers (e.g. curl -X PUT --data-binary @file), then call add-post-media-tool with upload_key set to key. kind "image" takes jpeg, png, webp or gif up to 8 MiB; kind "video" takes an MP4.')]
class GetMediaUploadUrlTool extends WorkspaceTool
{
    public function handle(Request $request, MediaStorageService $media): Response
    {
        $workspaceId = $this->bindWorkspace($request);
        if ($workspaceId === null) {
            return Response::error('This connection is not bound to a workspace. Reconnect and select a workspace.');
        }

        if ($denied = $this->authorize($request, 'create', Post::class)) {
            return $denied;
        }

        $validated = $request->validate(['kind' => ['required', 'in:image,video']]);
        $target = $media->uploadTarget($workspaceId, $validated['kind']);

        // A local disk signs a relative URL; the agent is not on the page's origin.
        return $this->json([...$target, 'url' => url($target['url']), 'method' => 'PUT']);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'kind' => $schema->string()->enum(['image', 'video'])->description('What you will upload.')->required(),
        ];
    }
}
