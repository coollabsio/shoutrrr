<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\WorkspaceTool;
use App\Models\PostingSchedule;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('Get the bound workspace posting schedule: timezone and the recurring weekly time slots used when queueing posts.')]
#[IsReadOnly]
class GetPostingScheduleTool extends WorkspaceTool
{
    public function handle(Request $request): Response|ResponseFactory
    {
        $workspaceId = $this->bindWorkspace($request);

        if ($workspaceId === null) {
            return Response::error('This connection is not bound to a workspace. Reconnect and select a workspace.');
        }

        $schedule = PostingSchedule::query()
            ->where('workspace_id', $workspaceId)
            ->with('slots')
            ->first();

        if ($schedule === null) {
            return Response::structured(['timezone' => null, 'slots' => []]);
        }

        return Response::structured([
            'timezone' => $schedule->timezone,
            'slots' => $schedule->slots->map(fn ($slot): array => [
                'weekday' => $slot->weekday,
                'hour' => $slot->hour,
                'minute' => $slot->minute,
            ])->values()->all(),
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'timezone' => $schema->string()->nullable()->description('IANA timezone the slots are in; null when the workspace has no schedule.'),
            'slots' => $schema->array()->items($schema->object([
                'weekday' => $schema->integer()->description('0 = Sunday … 6 = Saturday.'),
                'hour' => $schema->integer(),
                'minute' => $schema->integer(),
            ]))->required(),
        ];
    }
}
