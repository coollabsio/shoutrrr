<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\WorkspaceTool;
use App\Mcp\Tools\Concerns\WritesWorkspace;
use App\Models\Post;
use App\Models\PostShare;
use App\Support\UuidKey;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Description('Revoke a share link for a post in the bound workspace.')]
#[IsDestructive]
class DeleteShareTool extends WorkspaceTool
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

        $validated = $request->validate([
            'post_id' => ['required', 'string'],
            'share_id' => ['required', 'string'],
        ]);

        $post = UuidKey::find(Post::query(), $validated['post_id']);
        if ($post === null) {
            return Response::error('No post with that id exists in this workspace.');
        }

        if ($denied = $this->authorize($request, 'update', $post)) {
            return $denied;
        }

        $share = UuidKey::find(PostShare::query(), $validated['share_id']);
        if ($share === null || $share->post_id !== $post->id) {
            return Response::error('No share with that id exists for this post.');
        }

        $share->forceFill(['revoked_at' => now()])->save();

        return Response::structured(['revoked' => true]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'post_id' => $schema->string()->description('Id of the post.')->required(),
            'share_id' => $schema->string()->description('Id of the share link to revoke.')->required(),
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'revoked' => $schema->boolean()->required(),
        ];
    }
}
