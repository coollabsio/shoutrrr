<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Schemas\CommentOutputSchema;
use App\Mcp\Tools\Concerns\HandlesCommentActions;
use App\Mcp\Tools\Concerns\RequiresEngagement;
use App\Mcp\Tools\Concerns\WorkspaceTool;
use App\Services\Engagement\CommentResponses;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('List comment threads on your published posts, newest activity first. An id is the thread\'s opening comment; pass it to get_comment_thread, reply_to_comment and the other comment tools.')]
#[IsReadOnly]
class ListCommentThreadsTool extends WorkspaceTool
{
    use HandlesCommentActions;
    use RequiresEngagement;

    public function handle(Request $request, CommentResponses $responses): Response|ResponseFactory
    {
        if ($this->bindWorkspace($request) === null) {
            return Response::error(self::NOT_BOUND);
        }

        return Response::structured($responses->threads($request->validate(CommentResponses::filterRules(paginated: true))));
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            ...CommentOutputSchema::filters($schema),
            'limit' => $schema->integer()->description('Threads per page (1-100, default 25).'),
            'cursor' => $schema->string()->description('next_cursor from the previous page. Omit for the first page.'),
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'data' => $schema->array()->items(CommentOutputSchema::thread($schema))->required(),
            'next_cursor' => $schema->string()->nullable()->description('Pass as cursor to fetch the next page; null on the last page.'),
            'has_more' => $schema->boolean()->required(),
        ];
    }
}
