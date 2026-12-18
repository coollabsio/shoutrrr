<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Schemas\CommentOutputSchema;
use App\Mcp\Tools\Concerns\HandlesCommentActions;
use App\Mcp\Tools\Concerns\WorkspaceTool;
use App\Mcp\Tools\Concerns\WritesEngagement;
use App\Models\PostTargetReply;
use App\Services\Engagement\CommentActions;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Description('Archive a comment thread, removing it from the default inbox view. Safe to repeat.')]
#[IsIdempotent]
class ArchiveCommentThreadTool extends WorkspaceTool
{
    use HandlesCommentActions;
    use WritesEngagement;

    public function handle(Request $request, CommentActions $actions): Response|ResponseFactory
    {
        if ($this->bindWorkspace($request) === null) {
            return Response::error(self::NOT_BOUND);
        }

        if ($denied = $this->requireWriteAccess($request)) {
            return $denied;
        }

        return $this->idempotent($request, function () use ($request, $actions): array|Response {
            $request->validate(['thread_or_comment_id' => ['required', 'string']]);
            $comment = $this->findComment($request, 'thread_or_comment_id');

            if (! $comment instanceof PostTargetReply) {
                return Response::error(self::COMMENT_NOT_FOUND);
            }

            $actions->archiveThread($comment);

            return ['thread_id' => $comment->id, 'archived' => true];
        });
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'thread_or_comment_id' => $schema->string()->description('A thread id from list_comment_threads, or the id of any comment in the thread.')->required(),
            'idempotency_key' => CommentOutputSchema::idempotencyKey($schema),
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'thread_id' => $schema->string()->required(),
            'archived' => $schema->boolean()->required(),
        ];
    }
}
