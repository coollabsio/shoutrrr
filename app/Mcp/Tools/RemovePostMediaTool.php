<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\WorkspaceTool;
use App\Models\PostMedia;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;

#[Description('Permanently delete an image or video from the workspace media library by id. Media attached to a post requires confirm=true; sent media cannot be deleted.')]
class RemovePostMediaTool extends WorkspaceTool
{
    public function handle(Request $request): Response
    {
        if ($this->bindWorkspace($request) === null) {
            return Response::error('This connection is not bound to a workspace. Reconnect and select a workspace.');
        }

        $validated = $request->validate(['media_id' => ['required', 'string']]);

        $media = PostMedia::query()->whereKey($validated['media_id'])->first();
        if ($media === null) {
            return Response::error('No media with that id exists in this workspace.');
        }

        if ($media->isLocked()) {
            return Response::error('This media has been sent or its post can no longer be edited.');
        }

        if ($media->post_id !== null && $unconfirmed = $this->requireConfirmation($request, 'This will permanently delete the media from a post.')) {
            return $unconfirmed;
        }

        $media->delete();

        return Response::text(json_encode(['deleted' => true, 'id' => $validated['media_id']], JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'media_id' => $schema->string()->description('Id of the media to remove.')->required(),
            'confirm' => $schema->boolean()->description('Must be true to delete media attached to a post.'),
        ];
    }
}
