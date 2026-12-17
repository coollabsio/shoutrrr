<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Schemas\CommentOutputSchema;
use App\Mcp\Support\StoredToolError;
use App\Mcp\Tools\Concerns\HandlesCommentActions;
use App\Mcp\Tools\Concerns\WorkspaceTool;
use App\Mcp\Tools\Concerns\WritesEngagement;
use App\Models\PostTargetReply;
use App\Services\Engagement\CommentActions;
use App\Support\CommentView;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Description('Remove your like from a comment. Safe to repeat: unliking an unliked comment succeeds.')]
#[IsIdempotent]
#[IsOpenWorld]
class UnlikeCommentTool extends WorkspaceTool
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

        return $this->idempotent($request, function () use ($request, $actions): array|Response|StoredToolError {
            $request->validate(['comment_id' => ['required', 'string']]);
            $comment = $this->findComment($request, 'comment_id');

            if (! $comment instanceof PostTargetReply) {
                return Response::error(self::COMMENT_NOT_FOUND);
            }

            $result = $actions->unlike($comment);

            if (! $result->isOk()) {
                return $this->failedOutcome($result, 'Could not remove the like.');
            }

            return ['comment' => CommentView::make($comment->load('media'))];
        });
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'comment_id' => $schema->string()->description('Id of the comment.')->required(),
            'idempotency_key' => CommentOutputSchema::idempotencyKey($schema),
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return ['comment' => CommentOutputSchema::comment($schema)->required()];
    }
}
