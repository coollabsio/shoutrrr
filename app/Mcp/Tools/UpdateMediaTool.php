<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\WorkspaceTool;
use App\Models\Post;
use App\Models\PostMedia;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;

#[Description('Set or clear the alt text (accessibility description) of an image or video, either not yet attached or attached to a post that can still be edited. To change the picture itself, edit the file yourself and add it again with add-post-media-tool.')]
class UpdateMediaTool extends WorkspaceTool
{
    public function handle(Request $request): Response
    {
        if ($this->bindWorkspace($request) === null) {
            return Response::error('This connection is not bound to a workspace. Reconnect and select a workspace.');
        }

        $validated = $request->validate([
            'media_id' => ['required', 'string'],
            'alt_text' => ['present', 'nullable', 'string', 'max:1000'],
        ]);

        $media = PostMedia::query()->with('post')->whereKey($validated['media_id'])->first();
        if ($media === null || $media->direct_message_id !== null) {
            return Response::error('No editable media with that id exists in this workspace.');
        }

        if ($denied = $this->authorize($request, $media->post === null ? 'create' : 'update', $media->post ?? Post::class)) {
            return $denied;
        }

        if ($media->post !== null && ! $media->post->status->isEditable()) {
            return Response::error('This post can no longer be edited.');
        }

        $media->update(['alt_text' => $validated['alt_text']]);

        return $this->json($media->refresh()->toView());
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'media_id' => $schema->string()->description('Id of the media.')->required(),
            'alt_text' => $schema->string()->description('The new alt text, or null to clear it.')->required(),
        ];
    }
}
