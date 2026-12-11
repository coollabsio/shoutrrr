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

#[Description('Get every comment in one thread, oldest first, including your own replies. Reading a thread does not mark it read; use mark_comment_thread_read.')]
#[IsReadOnly]
class GetCommentThreadTool extends WorkspaceTool
{
    use HandlesCommentActions;
    use RequiresEngagement;

    public function handle(Request $request, CommentResponses $responses): Response|ResponseFactory
    {
        if ($this->bindWorkspace($request) === null) {
            return Response::error(self::NOT_BOUND);
        }

        $request->validate(['thread_or_comment_id' => ['required', 'string']]);
        $comment = $this->findComment($request, 'thread_or_comment_id');

        if ($comment === null) {
            return Response::error(self::COMMENT_NOT_FOUND);
        }

        return Response::structured($responses->thread($comment));
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return ['thread_or_comment_id' => $schema->string()->description('A thread id from list_comment_threads, or the id of any comment in the thread.')->required()];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'post_excerpt' => $schema->string()->nullable(),
            'comments' => $schema->array()->items(CommentOutputSchema::comment($schema))->required(),
        ];
    }
}
