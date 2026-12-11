<?php

use App\Enums\McpAccess;
use App\Http\Middleware\CaptureMcpWorkspaceSelection;
use App\Listeners\BindWorkspaceToAccessToken;
use App\Mcp\Servers\ShoutrrrServer;
use App\Mcp\Tools\CheckPostTool;
use App\Mcp\Tools\CreateAccountSetTool;
use App\Mcp\Tools\CreatePostTool;
use App\Mcp\Tools\CreateShareLinkTool;
use App\Mcp\Tools\DeletePostTool;
use App\Mcp\Tools\GetPostTool;
use App\Mcp\Tools\ListPostsTool;
use App\Mcp\Tools\PublishPostTool;
use App\Mcp\Tools\SchedulePostTool;
use App\Mcp\Tools\UpdatePostTool;
use App\Models\McpGrantWorkspace;
use App\Models\Post;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMembership;
use Illuminate\Http\Request;
use Laravel\Mcp\Request as McpRequest;
use Laravel\Mcp\Response;
use Laravel\Passport\Events\AccessTokenCreated;
use Laravel\Passport\Events\AccessTokenRevoked;

function consentRequest(User $user, Workspace $workspace, ?string $access): Request
{
    $payload = ['workspace_id' => $workspace->id, 'client_id' => 'client-ro'];
    if ($access !== null) {
        $payload['access'] = $access;
    }

    $request = Request::create('/oauth/authorize', 'POST', $payload);
    $request->setUserResolver(fn () => $user);

    return $request;
}

function consentingMember(): array
{
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    WorkspaceMembership::factory()->owner()->create(['user_id' => $user->id, 'workspace_id' => $workspace->id]);

    return [$user, $workspace];
}

test('consent stores the chosen access level', function (): void {
    [$user, $workspace] = consentingMember();

    (new CaptureMcpWorkspaceSelection)->handle(consentRequest($user, $workspace, 'read_only'), fn ($r) => response('ok'));

    expect(McpGrantWorkspace::query()->sole()->access)->toBe(McpAccess::ReadOnly);
});

test('consent defaults to full access', function (?string $access): void {
    [$user, $workspace] = consentingMember();

    (new CaptureMcpWorkspaceSelection)->handle(consentRequest($user, $workspace, $access), fn ($r) => response('ok'));

    expect(McpGrantWorkspace::query()->sole()->access)->toBe(McpAccess::Full);
})->with(['missing' => [null], 'invalid' => ['admin']]);

test('access level survives token refresh', function (): void {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    McpGrantWorkspace::create([
        'user_id' => $user->id,
        'client_id' => 'client-ro',
        'workspace_id' => $workspace->id,
        'access_token_id' => 'token-a',
        'access' => McpAccess::ReadOnly,
    ]);

    $listener = new BindWorkspaceToAccessToken;
    $listener->handleRevoked(new AccessTokenRevoked('token-a'));
    $listener->handle(new AccessTokenCreated('token-b', $user->id, 'client-ro'));

    $grant = McpGrantWorkspace::query()->where('access_token_id', 'token-b')->sole();
    expect($grant->access)->toBe(McpAccess::ReadOnly);
});

test('existing grants default to full access', function (): void {
    $grant = McpGrantWorkspace::create([
        'user_id' => User::factory()->create()->id,
        'client_id' => 'legacy',
        'workspace_id' => Workspace::factory()->create()->id,
        'access_token_id' => 'token-legacy',
    ]);

    expect($grant->fresh()->access)->toBe(McpAccess::Full);
});

test('read-only connections do not list write tools', function (): void {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    bindTokenToWorkspace($user, $workspace, McpAccess::ReadOnly);

    ShoutrrrServer::actingAs($user)->tools()
        ->assertRegistered([GetPostTool::class, ListPostsTool::class, CheckPostTool::class])
        ->assertNotRegistered([
            CreatePostTool::class,
            UpdatePostTool::class,
            SchedulePostTool::class,
            PublishPostTool::class,
            DeletePostTool::class,
            CreateAccountSetTool::class,
            CreateShareLinkTool::class,
        ]);
});

test('read-only connections cannot call write tools', function (): void {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    bindTokenToWorkspace($user, $workspace, McpAccess::ReadOnly);

    ShoutrrrServer::actingAs($user)->tool(CreatePostTool::class, [
        'base_text' => 'nope',
        'destination' => ['kind' => 'all'],
    ])->assertHasErrors();

    expect(Post::query()->count())->toBe(0);
});

test('the write guard refuses even when the tool is reached', function (): void {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    bindTokenToWorkspace($user, $workspace, McpAccess::ReadOnly);
    $this->actingAs($user);

    $tool = app(CreatePostTool::class);
    $response = app()->call([$tool, 'handle'], ['request' => new McpRequest(['base_text' => 'nope', 'destination' => ['kind' => 'all']])]);

    expect($response)->toBeInstanceOf(Response::class)
        ->and($response->isError())->toBeTrue()
        ->and((string) $response->content())->toContain('This connection is read-only.')
        ->and(Post::query()->count())->toBe(0);
});

test('full connections still list write tools', function (): void {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    bindTokenToWorkspace($user, $workspace);

    ShoutrrrServer::actingAs($user)->tools()->assertRegistered([CreatePostTool::class, PublishPostTool::class]);
});
