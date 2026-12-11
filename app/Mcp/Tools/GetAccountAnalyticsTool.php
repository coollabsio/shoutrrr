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

#[Description('Per-account follower analytics over a rolling window: latest followers, change, and a daily follower series. Optionally limited to one account. Discord webhooks are excluded.')]
#[IsReadOnly]
class GetAccountAnalyticsTool extends WorkspaceTool
{
    use RequiresMetrics;

    public function handle(Request $request, AnalyticsResponses $responses): Response|ResponseFactory
    {
        if ($this->bindWorkspace($request) === null) {
            return Response::error('This connection is not bound to a workspace. Reconnect and select a workspace.');
        }

        return Response::structured($responses->accounts($request->validate(AnalyticsResponses::rules(account: true))));
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'days' => AnalyticsOutputSchema::days($schema),
            'account_id' => $schema->string()->description('Limit to one connected account id.'),
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'window' => AnalyticsOutputSchema::window($schema),
            'data' => $schema->array()->items($schema->object([
                'id' => $schema->string()->required(),
                'platform' => $schema->string(),
                'handle' => $schema->string()->nullable(),
                'display_name' => $schema->string()->nullable(),
                'latest_followers' => $schema->integer()->nullable(),
                'followers_delta' => $schema->integer()->nullable(),
                'series' => $schema->array(),
            ]))->required(),
        ];
    }
}
