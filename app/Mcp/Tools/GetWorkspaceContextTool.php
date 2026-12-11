<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\WorkspaceTool;
use App\Models\PostingSchedule;
use App\Models\Workspace;
use App\Services\Posts\NextSlotResolver;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('Get the bound workspace, its timezone and current local time, the next open posting slot, and whether this connection can make changes. Call this first to resolve relative times like "tomorrow at 9am" before scheduling.')]
#[IsReadOnly]
class GetWorkspaceContextTool extends WorkspaceTool
{
    public function handle(Request $request, NextSlotResolver $slots): Response|ResponseFactory
    {
        $workspaceId = $this->bindWorkspace($request);
        $workspace = $workspaceId === null ? null : Workspace::query()->find($workspaceId);

        if (! $workspace instanceof Workspace) {
            return Response::error('This connection is not bound to a workspace. Reconnect and select a workspace.');
        }

        $timezone = PostingSchedule::query()->where('workspace_id', $workspace->id)->value('timezone')
            ?? (string) config('app.timezone');
        $now = now($timezone);

        return Response::structured([
            'workspace' => ['id' => $workspace->id, 'name' => $workspace->name],
            'timezone' => $timezone,
            'now_local' => $now->toIso8601String(),
            'utc_offset' => $now->format('P'),
            'next_open_slot' => $slots->resolve($workspace)?->toIso8601String(),
            'access' => $this->access($request)->value,
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'workspace' => $schema->object([
                'id' => $schema->string(),
                'name' => $schema->string(),
            ])->required(),
            'timezone' => $schema->string()->required()->description('IANA timezone posting slots are in.'),
            'now_local' => $schema->string()->required()->description('Current time in that timezone, ISO 8601 with offset.'),
            'utc_offset' => $schema->string()->description('For example +05:30.'),
            'next_open_slot' => $schema->string()->nullable()->description('Next open queue slot as a UTC ISO 8601 instant; null when there is no posting schedule or it is full.'),
            'access' => $schema->string()->enum(['full', 'read_only'])->required()->description('read_only connections cannot use write tools.'),
        ];
    }
}
