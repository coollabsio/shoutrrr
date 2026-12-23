<?php

use App\Enums\Platform;
use App\Enums\PostStatus;
use App\Enums\PostTargetStatus;
use App\Mcp\Servers\ShoutrrrServer;
use App\Mcp\Tools\CheckPostTool;
use App\Models\ConnectedAccount;
use App\Models\Post;
use App\Models\PostTarget;

test('post responses carry readiness', function (): void {
    [$user, $workspace, $token] = issuedKey();
    $post = Post::factory()->for($workspace)->create(['author_id' => $user->id]);

    $this->withToken($token)->getJson("/api/v1/posts/{$post->id}")
        ->assertOk()
        ->assertJsonPath('post.readiness.publishable', false)
        ->assertJsonPath('post.readiness.issues', ['no_targets'])
        ->assertJsonPath('post.readiness.blocked', []);
});

test('readiness lists blocked targets with a human message', function (): void {
    [$user, $workspace, $token] = issuedKey();
    $post = Post::factory()->for($workspace)->create(['author_id' => $user->id]);
    $account = ConnectedAccount::factory()->for($workspace)->create(['platform' => Platform::Instagram->value]);
    PostTarget::factory()->for($post)->create([
        'connected_account_id' => $account->id,
        'platform' => Platform::Instagram->value,
        'sections' => ['caption only'],
    ]);

    $this->withToken($token)->getJson("/api/v1/posts/{$post->id}")
        ->assertOk()
        ->assertJsonPath('post.readiness.publishable', false)
        ->assertJsonPath('post.readiness.issues', [])
        ->assertJsonPath('post.readiness.blocked.0.connected_account_id', $account->id)
        ->assertJsonPath('post.readiness.blocked.0.issues', ['media_required'])
        ->assertJsonPath('post.readiness.blocked.0.message', 'Instagram needs at least one image or video.');
});

test('a publishable post reports publishable true', function (): void {
    [$user, $workspace, $token] = issuedKey();
    $post = Post::factory()->for($workspace)->create(['author_id' => $user->id]);
    $account = ConnectedAccount::factory()->for($workspace)->create(['platform' => Platform::X->value]);
    PostTarget::factory()->for($post)->create(['connected_account_id' => $account->id, 'sections' => ['hello']]);

    $this->withToken($token)->getJson("/api/v1/posts/{$post->id}")
        ->assertOk()
        ->assertJsonPath('post.readiness.publishable', true)
        ->assertJsonPath('post.readiness.issues', [])
        ->assertJsonPath('post.readiness.blocked', []);
});

test('create and update responses carry readiness', function (): void {
    [, , $token] = issuedKey();

    $id = $this->withToken($token)->postJson('/api/v1/posts', ['base_text' => 'hi', 'destination' => ['kind' => 'all']])
        ->assertCreated()
        ->assertJsonPath('post.readiness.issues', ['no_targets'])
        ->json('post.id');

    $this->withToken($token)->patchJson("/api/v1/posts/{$id}", ['base_text' => 'hey', 'destination' => ['kind' => 'all']])
        ->assertOk()
        ->assertJsonStructure(['post' => ['readiness' => ['publishable', 'issues', 'blocked']]]);
});

test('list responses do not carry readiness', function (): void {
    [$user, $workspace, $token] = issuedKey('read');
    Post::factory()->for($workspace)->create(['author_id' => $user->id]);

    $item = $this->withToken($token)->getJson('/api/v1/posts')->assertOk()->json('data.0');

    expect($item)->toBeArray()->not->toHaveKey('readiness');
});

test('check endpoint returns readiness only', function (): void {
    [$user, $workspace, $token] = issuedKey('read');
    $post = Post::factory()->for($workspace)->create(['author_id' => $user->id]);

    $response = $this->withToken($token)->getJson("/api/v1/posts/{$post->id}/check")
        ->assertOk()
        ->assertJsonPath('readiness.issues', ['no_targets']);

    expect($response->json())->not->toHaveKey('post');
});

test('check endpoint is scoped to the workspace', function (): void {
    [, , $token] = issuedKey('read');
    $foreign = Post::factory()->create();

    $this->withToken($token)->getJson("/api/v1/posts/{$foreign->id}/check")->assertNotFound();
});

test('a post that is publishing or was sent is not publishable, and says why', function (PostStatus $status, PostTargetStatus $targetStatus, string $issue): void {
    [$user, $workspace, $token] = issuedKey('read');
    $user->forceFill(['current_workspace_id' => $workspace->id])->save();
    bindTokenToWorkspace($user, $workspace);
    $post = Post::factory()->for($workspace)->create(['author_id' => $user->id, 'status' => $status]);
    addPublishableTarget($post)->update(['status' => $targetStatus]);

    $this->withToken($token)->getJson("/api/v1/posts/{$post->id}/check")
        ->assertOk()
        ->assertJsonPath('readiness.publishable', false)
        ->assertJsonPath('readiness.issues', [$issue]);
    $readiness = structuredContentOf(ShoutrrrServer::actingAs($user)->tool(CheckPostTool::class, ['post_id' => $post->id]))['readiness'];
    expect($readiness['publishable'])->toBeFalse()->and($readiness['issues'])->toBe([$issue]);
})->with([
    'publishing' => [PostStatus::Publishing, PostTargetStatus::Publishing, 'publishing'],
    'published' => [PostStatus::Published, PostTargetStatus::Published, 'published'],
    'partly sent, the rest skipped' => [PostStatus::Partial, PostTargetStatus::Skipped, 'nothing_to_send'],
]);

test('a failed post with an account left to send is still publishable', function (): void {
    [$user, $workspace, $token] = issuedKey('read');
    $post = Post::factory()->for($workspace)->create(['author_id' => $user->id, 'status' => PostStatus::Failed]);
    addPublishableTarget($post)->update(['status' => PostTargetStatus::Failed]);

    $this->withToken($token)->getJson("/api/v1/posts/{$post->id}/check")
        ->assertOk()
        ->assertJsonPath('readiness.publishable', true)
        ->assertJsonPath('readiness.issues', []);
});
