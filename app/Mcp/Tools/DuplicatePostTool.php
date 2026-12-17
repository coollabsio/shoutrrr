<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\WorkspaceTool;
use App\Models\Post;
use App\Services\Posts\PostDuplicator;
use App\Support\PostView;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;

#[Description('Copy a published, partly published, failed or missed post into a new draft with the same text, media and accounts. Returns the new draft.')]
class DuplicatePostTool extends WorkspaceTool
{
    public function handle(Request $request, PostDuplicator $duplicator): Response
    {
        if ($this->bindWorkspace($request) === null) {
            return Response::error('This connection is not bound to a workspace. Reconnect and select a workspace.');
        }

        if ($denied = $this->authorize($request, 'create', Post::class)) {
            return $denied;
        }

        $validated = $request->validate(['post_id' => ['required', 'string']]);

        $post = Post::query()->whereKey($validated['post_id'])->first();
        if ($post === null) {
            return Response::error('No post with that id exists in this workspace.');
        }

        if (! $duplicator->canDuplicate($post)) {
            return Response::error('This post cannot be copied to a draft.');
        }

        return $this->json(PostView::make($duplicator->duplicate($post)->fresh(['targets.account', 'media'])));
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return ['post_id' => $schema->string()->description('Id of the post to copy.')->required()];
    }
}
