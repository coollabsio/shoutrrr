<?php

use App\Jobs\PublishPostTarget;
use App\Mcp\Servers\ShoutrrrServer;
use App\Mcp\Tools\CreatePostTool;
use App\Mcp\Tools\CreateShareLinkTool;
use App\Mcp\Tools\PublishPostTool;
use App\Mcp\Tools\QueuePostTool;
use App\Models\IdempotencyKey;
use App\Models\McpGrantWorkspace;
use App\Models\Post;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\Fluent\AssertableJson;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\AccessToken;

/**
 * @return array{0: User, 1: Workspace}
 */
function idempotentActor(): array
{
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $user->forceFill(['current_workspace_id' => $workspace->id])->save();
    bindTokenToWorkspace($user, $workspace);

    return [$user, $workspace];
}

function createdPostId(TestResponse|Laravel\Mcp\Server\Testing\TestResponse $response): string
{
    $id = null;
    $response->assertStructuredContent(function (AssertableJson $json) use (&$id): void {
        $id = $json->toArray()['id'];
        $json->etc();
    });

    return (string) $id;
}

test('create_post with the same idempotency key creates one post', function (): void {
    [$user] = idempotentActor();
    $args = ['base_text' => 'once', 'destination' => ['kind' => 'all'], 'idempotency_key' => 'a'];

    $first = createdPostId(ShoutrrrServer::actingAs($user)->tool(CreatePostTool::class, $args)->assertOk());
    $second = createdPostId(ShoutrrrServer::actingAs($user)->tool(CreatePostTool::class, $args)->assertOk());

    expect($second)->toBe($first)
        ->and(Post::query()->count())->toBe(1);
});

test('create_post without a key creates a post each time', function (): void {
    [$user] = idempotentActor();
    $args = ['base_text' => 'twice', 'destination' => ['kind' => 'all']];

    ShoutrrrServer::actingAs($user)->tool(CreatePostTool::class, $args)->assertOk();
    ShoutrrrServer::actingAs($user)->tool(CreatePostTool::class, $args)->assertOk();

    expect(Post::query()->count())->toBe(2);
});

test('a different payload with the same key errors', function (): void {
    [$user] = idempotentActor();

    ShoutrrrServer::actingAs($user)->tool(CreatePostTool::class, ['base_text' => 'a', 'destination' => ['kind' => 'all'], 'idempotency_key' => 'k'])->assertOk();
    ShoutrrrServer::actingAs($user)->tool(CreatePostTool::class, ['base_text' => 'b', 'destination' => ['kind' => 'all'], 'idempotency_key' => 'k'])
        ->assertHasErrors(['Idempotency-Key was already used with a different request.']);

    expect(Post::query()->count())->toBe(1);
});

test('an invalid idempotency key errors', function (): void {
    [$user] = idempotentActor();

    ShoutrrrServer::actingAs($user)->tool(CreatePostTool::class, ['base_text' => 'a', 'destination' => ['kind' => 'all'], 'idempotency_key' => "bad key\n"])
        ->assertHasErrors(['idempotency_key must be 1-255 visible ASCII characters.']);
});

test('publish_post_now replays without dispatching twice', function (): void {
    Queue::fake();
    [$user, $workspace] = idempotentActor();
    $post = Post::factory()->for($workspace)->create();
    addPublishableTarget($post);
    $args = ['post_id' => $post->id, 'confirm' => true, 'idempotency_key' => 'pub-1'];

    ShoutrrrServer::actingAs($user)->tool(PublishPostTool::class, $args)->assertOk();
    ShoutrrrServer::actingAs($user)->tool(PublishPostTool::class, $args)->assertOk();

    Queue::assertPushedTimes(PublishPostTarget::class, 1);
});

test('mcp keys survive a token refresh', function (): void {
    [$user] = idempotentActor();
    $args = ['base_text' => 'refresh', 'destination' => ['kind' => 'all'], 'idempotency_key' => 'r'];
    $first = createdPostId(ShoutrrrServer::actingAs($user)->tool(CreatePostTool::class, $args)->assertOk());

    $newTokenId = Str::random(80);
    McpGrantWorkspace::query()->update(['access_token_id' => $newTokenId]);
    $user->withAccessToken(new AccessToken(['oauth_access_token_id' => $newTokenId]));

    $second = createdPostId(ShoutrrrServer::actingAs($user)->tool(CreatePostTool::class, $args)->assertOk());

    expect($second)->toBe($first)->and(Post::query()->count())->toBe(1);
});

test('a failed call does not store the key', function (): void {
    [$user, $workspace] = idempotentActor();
    $post = Post::factory()->for($workspace)->create();
    addPublishableTarget($post);

    ShoutrrrServer::actingAs($user)->tool(QueuePostTool::class, ['post_id' => $post->id, 'idempotency_key' => 'q'])
        ->assertHasErrors();

    expect(IdempotencyKey::query()->count())->toBe(0);
});

test('create_share_link never stores the secret link for replay', function (): void {
    [$user, $workspace] = idempotentActor();
    $post = Post::factory()->for($workspace)->create();

    ShoutrrrServer::actingAs($user)->tool(CreateShareLinkTool::class, ['post_id' => $post->id, 'idempotency_key' => 'share-1'])->assertOk();

    expect(IdempotencyKey::query()->count())->toBe(0);
});
