<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Schemas\AnalyticsOutputSchema;
use App\Mcp\Tools\Concerns\RequiresMetrics;
use App\Mcp\Tools\Concerns\WorkspaceTool;
use App\Services\Analytics\AnalyticsResponses;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('Headline analytics for the workspace over a rolling window: total followers, engagement and posts with change versus the previous window, plus the best and worst performing posts.')]
#[IsReadOnly]
class GetAnalyticsSummaryTool extends WorkspaceTool
{
    use RequiresMetrics;

    public function handle(Request $request, AnalyticsResponses $responses): Response|ResponseFactory
    {
        if ($this->bindWorkspace($request) === null) {
            return Response::error('This connection is not bound to a workspace. Reconnect and select a workspace.');
        }

        return Response::structured($responses->summary($request->validate(AnalyticsResponses::rules())));
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return ['days' => AnalyticsOutputSchema::days($schema)];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'window' => AnalyticsOutputSchema::window($schema),
            'summary' => $schema->object([
                'account_count' => $schema->integer(),
                'followers' => $schema->object(['value' => $schema->integer(), 'delta' => $schema->integer()->nullable()]),
                'engagement' => $schema->object(['value' => $schema->integer(), 'delta' => $schema->integer()->nullable()]),
                'posts' => $schema->object(['value' => $schema->integer(), 'delta' => $schema->integer()->nullable()]),
            ])->required(),
            'comparison' => $schema->object([
                'top' => $schema->array(),
                'bottom' => $schema->array(),
            ])->required(),
        ];
    }
}
