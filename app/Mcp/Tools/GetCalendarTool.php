<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Enums\PostStatus;
use App\Mcp\Schemas\PostOutputSchema;
use App\Mcp\Tools\Concerns\WorkspaceTool;
use App\Models\Post;
use App\Support\PostListItem;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('List scheduled and published posts for a calendar month (YYYY-MM), padded to a 6-week grid.')]
#[IsReadOnly]
class GetCalendarTool extends WorkspaceTool
{
    public function handle(Request $request): Response|ResponseFactory
    {
        if ($this->bindWorkspace($request) === null) {
            return Response::error('This connection is not bound to a workspace. Reconnect and select a workspace.');
        }

        $validated = $request->validate([
            'month' => ['required', 'string', 'regex:/^\d{4}-\d{2}$/'],
        ], [
            'month.regex' => 'Provide the month as YYYY-MM, for example 2026-06.',
        ]);

        $anchor = CarbonImmutable::createFromFormat('Y-m-d', "{$validated['month']}-01")->startOfMonth();
        $start = $anchor->startOfWeek(CarbonImmutable::SUNDAY);
        $end = $start->addDays(41)->endOfDay();

        $posts = Post::query()
            ->with(['author:id,name', 'targets', 'media'])
            ->whereIn('status', [
                PostStatus::Scheduled->value, PostStatus::Published->value,
                PostStatus::Partial->value, PostStatus::Failed->value,
            ])
            ->where(fn ($q) => $q
                ->whereBetween('scheduled_at', [$start, $end])
                ->orWhereBetween('published_at', [$start, $end]))
            ->orderByRaw('COALESCE(scheduled_at, published_at) ASC')
            ->get()
            ->map(fn (Post $post): array => PostListItem::make($post))
            ->values()
            ->all();

        return Response::structured(['month' => $validated['month'], 'posts' => $posts]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'month' => $schema->string()
                ->description('Calendar month as YYYY-MM, e.g. 2026-06.')
                ->required(),
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'month' => $schema->string(),
            'posts' => $schema->array()->items(PostOutputSchema::listItem($schema))->required(),
        ];
    }
}
