<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Schemas\AnalyticsOutputSchema;
use App\Mcp\Tools\Concerns\RequiresMetrics;
use App\Mcp\Tools\Concerns\WorkspaceTool;
use App\Services\Analytics\AnalyticsReport;
use App\Support\AnalyticsPostItem;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('List published posts in a rolling window with their engagement numbers per account, newest first. Optionally limited to one account, in which case only that account\'s numbers are counted.')]
#[IsReadOnly]
class ListPostAnalyticsTool extends WorkspaceTool
{
    use RequiresMetrics;

    public function handle(Request $request, AnalyticsReport $report): Response|ResponseFactory
    {
        if ($this->bindWorkspace($request) === null) {
            return Response::error('This connection is not bound to a workspace. Reconnect and select a workspace.');
        }

        $validated = $request->validate([
            'days' => ['nullable', 'integer'],
            'account_id' => ['nullable', 'string'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
            'cursor' => ['nullable', 'string'],
        ]);

        $page = $report->postPerformance(
            $report->clampDays($validated['days'] ?? null),
            $validated['account_id'] ?? null,
            $validated['cursor'] ?? null,
            (int) ($validated['limit'] ?? 25),
        );

        return Response::structured([
            'data' => array_map(AnalyticsPostItem::make(...), $page->items()),
            'next_cursor' => $page->nextCursor()?->encode(),
            'has_more' => $page->hasMorePages(),
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'days' => AnalyticsOutputSchema::days($schema),
            'account_id' => $schema->string()->description('Limit to one connected account id.'),
            'limit' => $schema->integer()->description('Posts per page (1-100, default 25).'),
            'cursor' => $schema->string()->description('next_cursor from the previous page. Omit for the first page.'),
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'data' => $schema->array()->items(AnalyticsOutputSchema::postItem($schema))->required(),
            'next_cursor' => $schema->string()->nullable()->description('Pass as cursor to fetch the next page; null on the last page.'),
            'has_more' => $schema->boolean()->required(),
        ];
    }
}
