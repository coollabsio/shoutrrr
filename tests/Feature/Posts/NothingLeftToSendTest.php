<?php

declare(strict_types=1);

use App\Enums\PostStatus;
use App\Enums\PostTargetStatus;
use App\Events\PostFinished;
use App\Jobs\PublishPostTarget;
use App\Mcp\Servers\ShoutrrrServer;
use App\Mcp\Tools\PublishPostTool;
use App\Models\Post;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Publishing\PublishDispatcher;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    Queue::fake();
    Event::fake([PostFinished::class]);
});

/** A partial post: one account has it, the other was skipped (its account turned off). */
function partialWithOnlySkippedLeft(User $user, Workspace $workspace): Post
{
    $post = Post::factory()->for($workspace)->create(['author_id' => $user->id, 'status' => PostStatus::Partial]);
    addPublishableTarget($post)->update(['status' => PostTargetStatus::Published, 'remote_id' => 'live-1']);
    addPublishableTarget($post)->update(['status' => PostTargetStatus::Skipped]);

    return $post;
}

function expectNothingSent(Post $post): void
{
    expect($post->fresh()->status)->toBe(PostStatus::Partial);
    Queue::assertNotPushed(PublishPostTarget::class);
    Event::assertNotDispatched(PostFinished::class);
}

test('REST refuses to publish a post with nothing left to send', function (): void {
    [$user, $workspace, $token] = issuedKey();
    $post = partialWithOnlySkippedLeft($user, $workspace);

    $this->withToken($token)->postJson("/api/v1/posts/{$post->id}/publish")
        ->assertStatus(409)
        ->assertJsonPath('message', PublishDispatcher::NOTHING_TO_SEND)
        ->assertJsonPath('post.status', 'partial');

    expectNothingSent($post);
});

test('MCP refuses to publish a post with nothing left to send', function (): void {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $user->forceFill(['current_workspace_id' => $workspace->id])->save();
    bindTokenToWorkspace($user, $workspace);
    $post = partialWithOnlySkippedLeft($user, $workspace);

    ShoutrrrServer::actingAs($user)
        ->tool(PublishPostTool::class, ['post_id' => $post->id, 'confirm' => true])
        ->assertHasErrors([PublishDispatcher::NOTHING_TO_SEND]);

    expectNothingSent($post);
});

test('the web refuses to publish a post with nothing left to send', function (): void {
    [$user, $workspace] = ownerActingIn();
    $post = partialWithOnlySkippedLeft($user, $workspace);

    $this->postJson("/posts/{$post->id}/publish")
        ->assertStatus(409)
        ->assertJsonPath('message', PublishDispatcher::NOTHING_TO_SEND)
        ->assertJsonPath('post.id', $post->id);

    expectNothingSent($post);
});
