<?php

declare(strict_types=1);

use App\Enums\McpAccess;
use App\Models\McpGrantWorkspace;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\Artisan;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    if (! file_exists(storage_path('oauth-private.key'))) {
        Artisan::call('passport:keys', ['--no-interaction' => true]);
    }
});

/**
 * @return array{0: User, 1: Workspace}
 */
function agentsPageUserInWorkspace(string $role, ?Workspace $workspace = null): array
{
    $user = User::factory()->create();
    $workspace ??= Workspace::factory()->create();
    $workspace->members()->create(['user_id' => $user->id, 'role' => $role]);
    $user->forceFill(['current_workspace_id' => $workspace->id])->save();

    return [$user, $workspace];
}

test('member sees own agents only', function () {
    [$member, $workspace] = agentsPageUserInWorkspace('member');
    [$owner] = agentsPageUserInWorkspace('owner', $workspace);
    $own = bindTokenToWorkspace($member, $workspace, McpAccess::Full);
    bindTokenToWorkspace($owner, $workspace, McpAccess::Full);

    $this->actingAs($member)->get('/settings/workspace/agents')
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/workspace/agents')
            ->where('canManage', false)
            ->has('agents', 1)
            ->where('agents.0.id', $own->id)
            ->where('mcpUrl', url('/mcp')));
});

test('manager sees everyone\'s with connected-by', function () {
    [$member, $workspace] = agentsPageUserInWorkspace('member');
    [$owner] = agentsPageUserInWorkspace('owner', $workspace);
    bindTokenToWorkspace($member, $workspace, McpAccess::Full);
    bindTokenToWorkspace($owner, $workspace, McpAccess::ReadOnly);

    $this->actingAs($owner)->get('/settings/workspace/agents')
        ->assertInertia(fn (Assert $page) => $page
            ->where('canManage', true)
            ->has('agents', 2)
            ->has('agents.0.user.email'));
});

test('member cannot revoke a teammate\'s connection (403)', function () {
    [$member, $workspace] = agentsPageUserInWorkspace('member');
    [$owner] = agentsPageUserInWorkspace('owner', $workspace);
    $grant = bindTokenToWorkspace($owner, $workspace, McpAccess::Full);

    $this->actingAs($member)->delete("/settings/workspace/agents/{$grant->id}")->assertForbidden();

    expect(McpGrantWorkspace::query()->find($grant->id))->not->toBeNull();
});

test('member can revoke their own connection', function () {
    [$member, $workspace] = agentsPageUserInWorkspace('member');
    $grant = bindTokenToWorkspace($member, $workspace, McpAccess::Full);

    $this->actingAs($member)->delete("/settings/workspace/agents/{$grant->id}")->assertRedirect();

    expect(McpGrantWorkspace::query()->find($grant->id))->toBeNull();
});

test('manager can revoke a teammate\'s connection', function () {
    [$member, $workspace] = agentsPageUserInWorkspace('member');
    [$owner] = agentsPageUserInWorkspace('owner', $workspace);
    $grant = bindTokenToWorkspace($member, $workspace, McpAccess::Full);

    $this->actingAs($owner)->delete("/settings/workspace/agents/{$grant->id}")
        ->assertRedirect()
        ->assertSessionHas('success');

    expect(McpGrantWorkspace::query()->find($grant->id))->toBeNull();
});

test('another workspace\'s grant is 404', function () {
    [$owner] = agentsPageUserInWorkspace('owner');
    [$other, $otherWorkspace] = agentsPageUserInWorkspace('owner');
    $grant = bindTokenToWorkspace($other, $otherWorkspace, McpAccess::Full);

    $this->actingAs($owner)->delete("/settings/workspace/agents/{$grant->id}")->assertNotFound();
});

test('a malformed grant id is 404', function () {
    [$owner] = agentsPageUserInWorkspace('owner');
    $queries = queriesBinding('not-a-uuid');

    $this->actingAs($owner)->delete('/settings/workspace/agents/not-a-uuid')->assertNotFound();

    expect($queries->getArrayCopy())->toBe([]);
});
