<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Schemas\PostOutputSchema;
use App\Mcp\Tools\Concerns\WorkspaceTool;
use App\Models\Post;
use App\Support\ApiCursor;
use App\Support\PostListItem;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('List posts in the bound workspace. Optionally filter by status or a text query.')]
#[IsReadOnly]
class ListPostsTool extends WorkspaceTool
{
    public function handle(Request $request): Response|ResponseFactory
    {
        if ($this->bindWorkspace($request) === null) {
            return Response::error('This connection is not bound to a workspace. Reconnect and select a workspace.');
        }

        $validated = $request->validate([
            'status' => ['nullable', 'string', 'in:draft,scheduled,publishing,published,partial,failed,deleted'],
            'q' => ['nullable', 'string', 'max:200'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
            'cursor' => ['nullable', 'string'],
        ]);

        $page = Post::query()
            ->with(['author:id,name', 'targets', 'media'])
            ->when($validated['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($validated['q'] ?? null, fn ($query, $q) => $query->whereLike('base_text', "%{$q}%"))
            ->orderBy('id', 'desc')
            ->cursorPaginate($validated['limit'] ?? 20, ['*'], 'cursor', ApiCursor::check($validated['cursor'] ?? null, ['id' => ApiCursor::UUID]))
            ->through(fn (Post $post): array => PostListItem::make($post));

        return Response::structured([
            'data' => $page->items(),
            'next_cursor' => $page->nextCursor()?->encode(),
            'has_more' => $page->hasMorePages(),
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'status' => $schema->string()
                ->enum(['draft', 'scheduled', 'publishing', 'published', 'partial', 'failed', 'deleted'])
                ->description('Filter to one post status.'),
            'q' => $schema->string()->description('Substring match on post text.'),
            'limit' => $schema->integer()->description('Posts per page (1-100, default 20).'),
            'cursor' => $schema->string()->description('next_cursor from the previous page. Omit for the first page.'),
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'data' => $schema->array()->items(PostOutputSchema::listItem($schema))->required(),
            'next_cursor' => $schema->string()->nullable()->description('Pass as cursor to fetch the next page; null on the last page.'),
            'has_more' => $schema->boolean()->required(),
        ];
    }
}
