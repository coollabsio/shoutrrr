<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\WorkspaceTool;
use App\Mcp\Tools\Concerns\WritesWorkspace;
use App\Models\Post;
use App\Services\Posts\PostDeleter;
use App\Support\UuidKey;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Description('Delete a post. A draft is removed permanently; a published post is also deleted from the connected accounts where possible. Irreversible. Requires confirm=true.')]
#[IsDestructive]
class DeletePostTool extends WorkspaceTool
{
    use WritesWorkspace;

    public function handle(Request $request, PostDeleter $deleter): Response|ResponseFactory
    {
        if ($this->bindWorkspace($request) === null) {
            return Response::error('This connection is not bound to a workspace. Reconnect and select a workspace.');
        }

        if ($denied = $this->requireWriteAccess($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'post_id' => ['required', 'string'],
            'confirm' => ['boolean'],
        ]);

        $post = UuidKey::find(Post::query(), $validated['post_id']);
        if ($post === null) {
            return Response::error('No post with that id exists in this workspace.');
        }

        if ($denied = $this->authorize($request, 'delete', $post)) {
            return $denied;
        }

        $consequence = $deleter->needsRemoteCleanup($post)
            ? 'This will delete the post from its connected accounts where possible.'
            : 'This will permanently delete the draft.';

        if ($unconfirmed = $this->requireConfirmation($request, $consequence)) {
            return $unconfirmed;
        }

        $remote = $deleter->delete($post);
        $notice = $post->stillLiveNotice();

        if (! $remote && $notice === null) {
            return Response::structured(['deleted' => true, 'remote' => false]);
        }

        return Response::structured([
            'deleted' => true,
            'remote' => $remote,
            'message' => trim(($remote ? 'Remote deletion queued for published targets. ' : 'Post deleted. ').$notice),
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'post_id' => $schema->string()->description('Id of the post to delete.')->required(),
            'confirm' => $schema->boolean()->description('Must be true to delete.'),
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'deleted' => $schema->boolean()->required(),
            'remote' => $schema->boolean()->description('True when published copies are being removed from the platforms.'),
            'message' => $schema->string(),
        ];
    }
}
