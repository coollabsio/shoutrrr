<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\WorkspaceTool;
use App\Mcp\Tools\Concerns\WritesWorkspace;
use App\Models\Post;
use App\Models\PostMedia;
use App\Support\UuidKey;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Description('Remove an image from the workspace media library by id.')]
#[IsDestructive]
class RemovePostMediaTool extends WorkspaceTool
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

        $validated = $request->validate(['media_id' => ['required', 'string']]);

        $media = UuidKey::find(PostMedia::query(), $validated['media_id']);
        if ($media === null) {
            return Response::error('No media with that id exists in this workspace.');
        }

        // Attached media is part of its post; an unattached upload falls under
        // the same gate as uploading it.
        $post = $media->post_id === null ? null : Post::query()->whereKey($media->post_id)->first();
        if ($denied = $this->authorize($request, $post === null ? 'create' : 'update', $post ?? Post::class)) {
            return $denied;
        }

        if (($refusal = $media->removalRefusal()) !== null) {
            return Response::error($refusal);
        }

        $media->delete();

        return Response::structured(['deleted' => true, 'id' => $validated['media_id']]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return ['media_id' => $schema->string()->description('Id of the media to remove.')->required()];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'deleted' => $schema->boolean()->required(),
            'id' => $schema->string(),
        ];
    }
}
