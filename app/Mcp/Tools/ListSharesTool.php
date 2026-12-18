<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\WorkspaceTool;
use App\Models\Post;
use App\Models\PostShare;
use App\Support\UuidKey;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('List active (non-revoked, non-expired) share links for a post in the bound workspace.')]
#[IsReadOnly]
class ListSharesTool extends WorkspaceTool
{
    public function handle(Request $request): Response|ResponseFactory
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

        $shares = $post->shares()
            ->whereNull('revoked_at')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->latest()
            ->get()
            ->map(fn (PostShare $s): array => [
                'id' => $s->id,
                'expires_at' => $s->expires_at?->toIso8601String(),
                'created_at' => $s->created_at->toIso8601String(),
            ])
            ->values()
            ->all();

        return Response::structured(['shares' => $shares]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'post_id' => $schema->string()->description('Id of the post whose shares to list.')->required(),
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'shares' => $schema->array()->items($schema->object([
                'id' => $schema->string(),
                'expires_at' => $schema->string()->nullable(),
                'created_at' => $schema->string(),
            ]))->required(),
        ];
    }
}
