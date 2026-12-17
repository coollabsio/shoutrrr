<?php

use App\Enums\WorkspaceRole;
use App\Mcp\Servers\ShoutrrrServer;
use App\Mcp\Tools\GetPostingScheduleTool;
use App\Mcp\Tools\UpdatePostingScheduleTool;
use App\Models\PostingSchedule;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMembership;

test('get_posting_schedule returns the workspace schedule and slots', function (): void {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $user->forceFill(['current_workspace_id' => $workspace->id])->save();
    bindTokenToWorkspace($user, $workspace);

    $schedule = PostingSchedule::factory()->for($workspace)->create(['timezone' => 'America/New_York']);
    $schedule->slots()->create(['weekday' => 1, 'hour' => 9, 'minute' => 30, 'position' => 0]);

    $response = ShoutrrrServer::actingAs($user)->tool(GetPostingScheduleTool::class, []);
    $response->assertOk()
        ->assertSee('America/New_York')
        ->assertSee('"minute": 30');
});

test('update_posting_schedule replaces the weekly slots for an admin', function (): void {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $user->forceFill(['current_workspace_id' => $workspace->id])->save();
    bindTokenToWorkspace($user, $workspace);
    WorkspaceMembership::query()->where('user_id', $user->id)->update(['role' => WorkspaceRole::Admin]);
    $schedule = PostingSchedule::factory()->for($workspace)->create();
    $schedule->slots()->create(['weekday' => 1, 'hour' => 9, 'minute' => 0, 'position' => 0]);

    ShoutrrrServer::actingAs($user)->tool(UpdatePostingScheduleTool::class, ['slots' => [
        ['weekday' => 2, 'hour' => 14, 'minute' => 15],
        ['weekday' => 2, 'hour' => 14, 'minute' => 15],
        ['weekday' => 5, 'hour' => 8],
    ]])->assertOk()->assertSee('"minute": 15');

    expect($schedule->slots()->get(['weekday', 'hour', 'minute'])->toArray())
        ->toBe([['weekday' => 2, 'hour' => 14, 'minute' => 15], ['weekday' => 5, 'hour' => 8, 'minute' => 0]]);
});

test('update_posting_schedule is refused for a plain member, like the web queue page', function (): void {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $user->forceFill(['current_workspace_id' => $workspace->id])->save();
    bindTokenToWorkspace($user, $workspace);

    ShoutrrrServer::actingAs($user)->tool(UpdatePostingScheduleTool::class, ['slots' => [['weekday' => 1, 'hour' => 9]]])
        ->assertHasErrors();

    expect(PostingSchedule::query()->where('workspace_id', $workspace->id)->exists())->toBeFalse();
});
