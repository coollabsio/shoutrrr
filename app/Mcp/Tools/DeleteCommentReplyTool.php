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
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Description('Delete one of your own replies from the platform and the inbox. Irreversible. Requires confirm=true. Only replies you sent (is_ours) can be deleted.')]
#[IsDestructive]
#[IsOpenWorld]
class DeleteCommentReplyTool extends WorkspaceTool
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
            $request->validate(['comment_id' => ['required', 'string'], 'confirm' => ['boolean']]);
            $comment = $this->findComment($request, 'comment_id');

            if (! $comment instanceof PostTargetReply) {
                return Response::error(self::COMMENT_NOT_FOUND);
            }

            if (! $comment->is_ours) {
                return Response::error('Only your own replies can be deleted.');
            }

            if ($unconfirmed = $this->requireConfirmation($request, "This will delete your reply on {$comment->platform->label()}.")) {
                return $unconfirmed;
            }

            $result = $actions->deleteOurReply($comment);

            if (! $result->isOk()) {
                return $this->failedOutcome($result, 'Could not delete this reply.');
            }

            return ['deleted' => true, 'comment_id' => $comment->id];
        });
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'comment_id' => $schema->string()->description('Id of your own reply to delete.')->required(),
            'confirm' => $schema->boolean()->description('Must be true to actually delete the reply.'),
            'idempotency_key' => CommentOutputSchema::idempotencyKey($schema),
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'deleted' => $schema->boolean()->required(),
            'comment_id' => $schema->string()->required(),
        ];
    }
}
