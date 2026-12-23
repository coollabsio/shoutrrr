<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Schemas\CommentOutputSchema;
use App\Mcp\Tools\Concerns\HandlesCommentActions;
use App\Mcp\Tools\Concerns\WorkspaceTool;
use App\Mcp\Tools\Concerns\WritesEngagement;
use App\Services\Engagement\CommentActions;
use App\Services\Engagement\CommentResponses;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Description('Mark every unread comment matching the filters as read. Takes the same filters as list_comment_threads. Returns how many comments changed.')]
#[IsIdempotent]
class MarkAllCommentsReadTool extends WorkspaceTool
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

        return $this->idempotent($request, function () use ($request, $actions): array {
            $input = $request->validate(CommentResponses::filterRules());

            return ['marked' => $actions->markAllRead(CommentResponses::filters($input))];
        });
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            ...CommentOutputSchema::filters($schema),
            'idempotency_key' => CommentOutputSchema::idempotencyKey($schema),
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return ['marked' => $schema->integer()->required()];
    }
}
