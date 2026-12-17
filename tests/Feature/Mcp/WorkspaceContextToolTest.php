<?php

use App\Enums\McpAccess;
use App\Mcp\Servers\ShoutrrrServer;
use App\Mcp\Tools\GetWorkspaceContextTool;
use App\Models\PostingSchedule;
use App\Models\User;
use App\Models\Workspace;

/**
 * @return array{0: User, 1: Workspace}
 */
function contextActor(McpAccess $access = McpAccess::Full): array
{
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create(['name' => 'Acme']);
    $user->forceFill(['current_workspace_id' => $workspace->id])->save();
    bindTokenToWorkspace($user, $workspace, $access);

    return [$user, $workspace];
}

test('get_workspace_context reports timezone, local time and the next open slot', function (): void {
    [$user, $workspace] = contextActor();
    PostingSchedule::factory()->for($workspace)->create(['timezone' => 'Asia/Kolkata'])
        ->slots()->create(['weekday' => 5, 'hour' => 9, 'minute' => 0, 'position' => 0]);
    $this->travelTo('2026-12-11 00:00:00 UTC');

    $content = structuredContentOf(ShoutrrrServer::actingAs($user)->tool(GetWorkspaceContextTool::class, [])->assertOk());

    expect($content['workspace'])->toBe(['id' => $workspace->id, 'name' => 'Acme'])
        ->and($content['timezone'])->toBe('Asia/Kolkata')
        ->and($content['utc_offset'])->toBe('+05:30')
        ->and($content['now_local'])->toStartWith('2026-12-11T05:30')
        ->and($content['next_open_slot'])->toBe('2026-12-11T03:30:00+00:00')
        ->and($content['access'])->toBe('full');
});

test('get_workspace_context falls back to the app timezone without a schedule', function (): void {
    [$user] = contextActor();

    $content = structuredContentOf(ShoutrrrServer::actingAs($user)->tool(GetWorkspaceContextTool::class, [])->assertOk());

    expect($content['timezone'])->toBe(config('app.timezone'))
        ->and($content['next_open_slot'])->toBeNull();
});

test('get_workspace_context reports read-only access', function (): void {
    [$user] = contextActor(McpAccess::ReadOnly);

    ShoutrrrServer::actingAs($user)->tool(GetWorkspaceContextTool::class, [])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json->where('access', 'read_only')->etc());
});
