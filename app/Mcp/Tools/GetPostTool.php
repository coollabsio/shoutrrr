<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Schemas\PostOutputSchema;
use App\Mcp\Tools\Concerns\WorkspaceTool;
use App\Models\Post;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('Get one post by id, including per-target publish status and attempts.')]
#[IsReadOnly]
class GetPostTool extends WorkspaceTool
{
    public function handle(Request $request): Response|ResponseFactory
    {
        $workspaceId = $this->bindWorkspace($request);

        if ($workspaceId === null) {
            return Response::error('This connection is not bound to a workspace. Reconnect and select a workspace.');
        }

        $validated = $request->validate([
            'post_id' => ['required', 'string'],
        ]);

        $post = Post::query()
            ->with(['targets.account', 'media'])
            ->whereKey($validated['post_id'])
            ->first();

        if ($post === null) {
            return Response::error('No post with that id exists in this workspace.');
        }

        return $this->postResponse($post);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'post_id' => $schema->string()
                ->description('The id of the post to fetch.')
                ->required(),
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return PostOutputSchema::properties($schema);
    }
}
