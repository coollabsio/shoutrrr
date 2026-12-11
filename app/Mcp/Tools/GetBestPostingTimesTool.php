<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Schemas\AnalyticsOutputSchema;
use App\Mcp\Tools\Concerns\RequiresMetrics;
use App\Mcp\Tools\Concerns\WorkspaceTool;
use App\Services\Analytics\AnalyticsReport;
use App\Services\Analytics\BestPostingTimes;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('Which weekday and hour slots earn the most engagement, in the workspace timezone. Weekdays are ISO (1=Monday to 7=Sunday), hours 0-23. Check enough_data before trusting the result.')]
#[IsReadOnly]
class GetBestPostingTimesTool extends WorkspaceTool
{
    use RequiresMetrics;

    public function handle(Request $request, AnalyticsReport $report, BestPostingTimes $times): Response|ResponseFactory
    {
        $workspaceId = $this->bindWorkspace($request);

        if ($workspaceId === null) {
            return Response::error('This connection is not bound to a workspace. Reconnect and select a workspace.');
        }

        $validated = $request->validate([
            'days' => ['nullable', 'integer'],
            'account_id' => ['nullable', 'string'],
        ]);

        return Response::structured($times->compute(
            $workspaceId,
            $report->clampDays($validated['days'] ?? null),
            $validated['account_id'] ?? null,
        ));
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
        $slot = fn (bool $nullableScore) => $schema->object([
            'weekday' => $schema->integer(),
            'hour' => $schema->integer(),
            'score' => $nullableScore ? $schema->number()->nullable() : $schema->number(),
            'posts' => $schema->integer(),
        ]);

        return [
            'timezone' => $schema->string()->required(),
            'days' => $schema->integer(),
            'enough_data' => $schema->boolean()->required(),
            'sample_size' => $schema->integer(),
            'min_posts_per_slot' => $schema->integer(),
            'min_sample' => $schema->integer(),
            'top' => $schema->array()->items($slot(false))->required(),
            'grid' => $schema->array()->items($slot(true))->required(),
        ];
    }
}
