<?php

declare(strict_types=1);

use App\Models\McpGrantWorkspace;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMembership;
use App\Services\Mcp\ConnectedAgents;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;

function connectedAgentsPing(string $bearer): TestResponse
{
    return test()->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'ping',
    ], ['Accept' => 'application/json, text/event-stream', 'Authorization' => 'Bearer '.$bearer]);
}

test('an MCP call stamps last_used_at at most once a minute', function (): void {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $grant = bindTokenToWorkspace($user, $workspace);
    $bearer = mcpBearerForGrant($grant);

    expect($grant->fresh()->last_used_at)->toBeNull();

    connectedAgentsPing($bearer)->assertOk();
    $first = $grant->fresh()->last_used_at;
    expect($first)->not->toBeNull();

    $this->travel(30)->seconds();
    connectedAgentsPing($bearer)->assertOk();
    expect($grant->fresh()->last_used_at->equalTo($first))->toBeTrue();

    $this->travel(31)->seconds();
    connectedAgentsPing($bearer)->assertOk();
    expect($grant->fresh()->last_used_at->greaterThan($first))->toBeTrue();
});

test('members see only their own connections and managers see all', function (): void {
    $workspace = Workspace::factory()->create();
    $alice = User::factory()->create();
    $bob = User::factory()->create();
    $aliceGrant = bindTokenToWorkspace($alice, $workspace);
    $bobGrant = bindTokenToWorkspace($bob, $workspace);

    $memberView = ConnectedAgents::list($workspace->id, $alice, false);
    expect($memberView)->toHaveCount(1)
        ->and($memberView[0]['id'])->toBe($aliceGrant->id)
        ->and($memberView[0]['user']['id'])->toBe($alice->id)
        ->and($memberView[0]['access'])->toBe('full');

    $managerView = ConnectedAgents::list($workspace->id, $alice, true);
    expect(collect($managerView)->pluck('id')->all())->toEqualCanonicalizing([$aliceGrant->id, $bobGrant->id]);
});

test('lists most recently used first, never-used last', function (): void {
    $workspace = Workspace::factory()->create();
    $user = User::factory()->create();
    $never = bindTokenToWorkspace($user, $workspace);
    $old = bindTokenToWorkspace($user, $workspace);
    $recent = bindTokenToWorkspace($user, $workspace);
    $old->forceFill(['last_used_at' => now()->subDays(2)])->save();
    $recent->forceFill(['last_used_at' => now()->subMinute()])->save();

    $ids = collect(ConnectedAgents::list($workspace->id, $user, false))->pluck('id')->all();

    expect($ids)->toBe([$recent->id, $old->id, $never->id]);
});

test('expired and pending bindings are not listed', function (): void {
    $workspace = Workspace::factory()->create();
    $user = User::factory()->create();
    $active = bindTokenToWorkspace($user, $workspace);
    $expired = bindTokenToWorkspace($user, $workspace);
    Passport::token()->newQuery()->whereKey($expired->access_token_id)->update(['expires_at' => now()->subHour()]);
    $pending = bindTokenToWorkspace($user, $workspace);
    $pending->forceFill(['access_token_id' => null])->save();

    $ids = collect(ConnectedAgents::list($workspace->id, $user, false))->pluck('id')->all();

    expect($ids)->toBe([$active->id])
        ->and(ConnectedAgents::isActive($expired->fresh()))->toBeFalse()
        ->and(ConnectedAgents::isActive($pending->fresh()))->toBeFalse();
});

test('an expired access token with a live refresh token is still active', function (): void {
    $workspace = Workspace::factory()->create();
    $user = User::factory()->create();
    $grant = bindTokenToWorkspace($user, $workspace);
    Passport::token()->newQuery()->whereKey($grant->access_token_id)->update(['expires_at' => now()->subHour()]);
    DB::table('oauth_refresh_tokens')->insert([
        'id' => Str::random(80),
        'access_token_id' => $grant->access_token_id,
        'revoked' => false,
        'expires_at' => now()->addDays(10),
    ]);

    expect(ConnectedAgents::isActive($grant->fresh()))->toBeTrue()
        ->and(ConnectedAgents::list($workspace->id, $user, false))->toHaveCount(1);
});

test('revoke kills access and refresh tokens and the next MCP call is 401', function (): void {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $grant = bindTokenToWorkspace($user, $workspace);
    $bearer = mcpBearerForGrant($grant);
    $tokenId = $grant->access_token_id;
    DB::table('oauth_refresh_tokens')->insert([
        'id' => Str::random(80),
        'access_token_id' => $tokenId,
        'revoked' => false,
        'expires_at' => now()->addDays(10),
    ]);

    connectedAgentsPing($bearer)->assertOk();

    ConnectedAgents::revoke($grant->fresh());

    expect(McpGrantWorkspace::query()->whereKey($grant->id)->exists())->toBeFalse()
        ->and((bool) DB::table('oauth_access_tokens')->where('id', $tokenId)->value('revoked'))->toBeTrue()
        ->and(DB::table('oauth_refresh_tokens')->where('access_token_id', $tokenId)->where('revoked', false)->count())->toBe(0);

    $this->app['auth']->forgetGuards();
    connectedAgentsPing($bearer)->assertUnauthorized();
});

test('revoke leaves the same client\'s other workspace connection active', function (): void {
    $user = User::factory()->create();
    $one = Workspace::factory()->create();
    $two = Workspace::factory()->create();
    $grantOne = bindTokenToWorkspace($user, $one);
    $grantTwo = bindTokenToWorkspace($user, $two);
    $grantTwo->forceFill(['client_id' => $grantOne->client_id])->save();

    ConnectedAgents::revoke($grantOne->fresh());

    expect(ConnectedAgents::isActive($grantTwo->fresh()))->toBeTrue()
        ->and(ConnectedAgents::list($two->id, $user, false))->toHaveCount(1);
});

test('removing a member revokes their tokens', function (): void {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $grant = bindTokenToWorkspace($user, $workspace);
    $tokenId = $grant->access_token_id;

    WorkspaceMembership::query()
        ->where('workspace_id', $workspace->id)
        ->where('user_id', $user->id)
        ->firstOrFail()
        ->delete();

    expect((bool) DB::table('oauth_access_tokens')->where('id', $tokenId)->value('revoked'))->toBeTrue()
        ->and(McpGrantWorkspace::query()->whereKey($grant->id)->exists())->toBeFalse();
});

test('connection list carries the client name', function (): void {
    $workspace = Workspace::factory()->create();
    $user = User::factory()->create();
    $grant = bindTokenToWorkspace($user, $workspace);
    DB::table('oauth_clients')->where('id', $grant->client_id)->update(['name' => 'Claude Desktop']);

    expect(ConnectedAgents::list($workspace->id, $user, false)[0]['agent_name'])->toBe('Claude Desktop');
});
