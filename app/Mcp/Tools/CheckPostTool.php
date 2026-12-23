<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Schemas\PostOutputSchema;
use App\Mcp\Tools\Concerns\WorkspaceTool;
use App\Models\Post;
use App\Services\Posts\PostReadiness;
use App\Support\UuidKey;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('Check whether a post can publish right now. Returns readiness: publishable, post-level issues (no_targets, publishing, published, deleted, nothing_to_send), and blocked accounts with issue codes and a human-readable message. Call it after changing a draft or once attached media finishes, before scheduling or publishing.')]
#[IsReadOnly]
class CheckPostTool extends WorkspaceTool
{
    public function handle(Request $request, PostReadiness $readiness): Response|ResponseFactory
    {
        if ($this->bindWorkspace($request) === null) {
            return Response::error('This connection is not bound to a workspace. Reconnect and select a workspace.');
        }

        $validated = $request->validate([
            'post_id' => ['required', 'string'],
        ]);

        $post = UuidKey::find(Post::query(), $validated['post_id']);

        if ($post === null) {
            return Response::error('No post with that id exists in this workspace.');
        }

        return Response::structured(['readiness' => $readiness->for($post)]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'post_id' => $schema->string()->description('The id of the post to check.')->required(),
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return ['readiness' => PostOutputSchema::readiness($schema)->required()];
    }
}
