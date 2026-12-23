<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\RequiresMetrics;
use App\Mcp\Tools\Concerns\WorkspaceTool;
use App\Models\Post;
use App\Services\Analytics\AnalyticsReport;
use App\Support\UuidKey;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('Get the latest numbers and capture history for each target of one post.')]
#[IsReadOnly]
class GetPostMetricsTool extends WorkspaceTool
{
    use RequiresMetrics;

    public function handle(Request $request, AnalyticsReport $report): Response|ResponseFactory
    {
        if ($this->bindWorkspace($request) === null) {
            return Response::error('This connection is not bound to a workspace. Reconnect and select a workspace.');
        }

        $validated = $request->validate(['post_id' => ['required', 'string']]);

        $post = UuidKey::find(Post::query(), $validated['post_id']);

        if ($post === null) {
            return Response::error('No post with that id exists in this workspace.');
        }

        return Response::structured(['post_id' => $post->id, 'targets' => $report->postMetrics($post)]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return ['post_id' => $schema->string()->description('The id of the post.')->required()];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'post_id' => $schema->string()->required(),
            'targets' => $schema->array()->items($schema->object([
                'id' => $schema->string(),
                'connected_account_id' => $schema->string(),
                'platform' => $schema->string(),
                'likes' => $schema->integer(),
                'comments' => $schema->integer(),
                'reposts' => $schema->integer(),
                'impressions' => $schema->integer()->nullable(),
                'metrics_status' => $schema->string()->nullable(),
                'captured_at' => $schema->string()->nullable(),
                'history' => $schema->array()->items($schema->object([
                    'captured_at' => $schema->string(),
                    'likes' => $schema->integer(),
                    'comments' => $schema->integer(),
                    'reposts' => $schema->integer(),
                    'impressions' => $schema->integer()->nullable(),
                ])),
            ]))->required(),
        ];
    }
}
