<?php

use App\Enums\Platform;
use App\Enums\PostStatus;
use App\Jobs\PublishPostTarget;
use App\Mcp\Servers\ShoutrrrServer;
use App\Mcp\Tools\PublishPostTool;
use App\Mcp\Tools\QueuePostTool;
use App\Mcp\Tools\SchedulePostTool;
use App\Models\ConnectedAccount;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Posts\PostReadiness;
use App\Services\Posts\PublishPrecheck;
use App\Services\Publishing\PublishDispatcher;
use Illuminate\Support\Facades\Queue;

/**
 * @return array{0: User, 1: Workspace}
 */
function mcpActor(): array
{
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $user->forceFill(['current_workspace_id' => $workspace->id])->save();
    bindTokenToWorkspace($user, $workspace);

    return [$user, $workspace];
}

test('schedule_post refuses a post with no targets', function (): void {
    [$user, $workspace] = mcpActor();
    $post = Post::factory()->for($workspace)->create();

    ShoutrrrServer::actingAs($user)->tool(SchedulePostTool::class, [
        'post_id' => $post->id,
        'scheduled_at' => now()->addDay()->toIso8601String(),
    ])->assertHasErrors()->assertSee('no_targets');

    expect($post->fresh()->status)->toBe(PostStatus::Draft);
});

test('schedule_post can still unschedule a non-publishable post', function (): void {
    [$user, $workspace] = mcpActor();
    $post = Post::factory()->for($workspace)->create(['status' => PostStatus::Scheduled, 'scheduled_at' => now()->addDay()]);

    ShoutrrrServer::actingAs($user)->tool(SchedulePostTool::class, ['post_id' => $post->id, 'scheduled_at' => null])
        ->assertOk();

    expect($post->fresh()->status)->toBe(PostStatus::Draft);
});

test('queue_post refuses a post with no targets', function (): void {
    [$user, $workspace] = mcpActor();
    $post = Post::factory()->for($workspace)->create();

    ShoutrrrServer::actingAs($user)->tool(QueuePostTool::class, ['post_id' => $post->id])
        ->assertHasErrors()->assertSee('no_targets');
});

test('schedule_post and queue_post require a subscription', function (): void {
    [$user, $workspace] = mcpActor();
    withoutSubscription($workspace);
    $post = Post::factory()->for($workspace)->create();
    addPublishableTarget($post);

    ShoutrrrServer::actingAs($user)->tool(SchedulePostTool::class, [
        'post_id' => $post->id,
        'scheduled_at' => now()->addDay()->toIso8601String(),
    ])->assertHasErrors(['Subscribe to publish this post.']);
    ShoutrrrServer::actingAs($user)->tool(QueuePostTool::class, ['post_id' => $post->id])
        ->assertHasErrors(['Subscribe to publish this post.']);
});

test('publish_post_now returns blocked targets', function (): void {
    Queue::fake();
    [$user, $workspace] = mcpActor();
    $post = Post::factory()->for($workspace)->create();
    $account = ConnectedAccount::factory()->for($workspace)->create(['platform' => Platform::Instagram->value]);
    PostTarget::factory()->for($post)->create(['connected_account_id' => $account->id, 'platform' => Platform::Instagram->value]);

    ShoutrrrServer::actingAs($user)->tool(PublishPostTool::class, ['post_id' => $post->id, 'confirm' => true])
        ->assertHasErrors()
        ->assertSee('media_required');

    Queue::assertNothingPushed();
    expect($post->fresh()->status)->toBe(PostStatus::Draft);
});

test('publish_post_now refuses an already published post', function (): void {
    Queue::fake();
    [$user, $workspace] = mcpActor();
    $post = Post::factory()->for($workspace)->create(['status' => PostStatus::Published]);
    addPublishableTarget($post);

    ShoutrrrServer::actingAs($user)->tool(PublishPostTool::class, ['post_id' => $post->id, 'confirm' => true])
        ->assertHasErrors(['This post is already publishing or published.']);

    Queue::assertNotPushed(PublishPostTarget::class);
});

test('publish_post_now refuses when another call publishes or deletes the post first', function (PostStatus $meanwhile, string $message): void {
    Queue::fake();
    [$user, $workspace] = mcpActor();
    $post = Post::factory()->for($workspace)->create();
    addPublishableTarget($post);

    // The other call lands after this one read the post as a draft.
    $readiness = Mockery::mock(PostReadiness::class, [app(PublishPrecheck::class), app(PublishDispatcher::class)])->makePartial();
    $readiness->shouldReceive('ensurePublishable')->andReturnUsing(function () use ($post, $meanwhile): void {
        Post::query()->whereKey($post->id)->toBase()->update(['status' => $meanwhile->value]);
    });
    app()->instance(PostReadiness::class, $readiness);

    ShoutrrrServer::actingAs($user)->tool(PublishPostTool::class, ['post_id' => $post->id, 'confirm' => true])
        ->assertHasErrors([$message]);

    expect($post->fresh()->status)->toBe($meanwhile);
    Queue::assertNotPushed(PublishPostTarget::class);
})->with([
    'publishing' => [PostStatus::Publishing, 'This post is already publishing or published.'],
    'deleted' => [PostStatus::Deleted, 'This post was deleted.'],
]);

test('publish_post_now says the post was deleted when a draft is removed before it is claimed', function (): void {
    Queue::fake();
    [$user, $workspace] = mcpActor();
    $post = Post::factory()->for($workspace)->create();
    addPublishableTarget($post);

    $readiness = Mockery::mock(PostReadiness::class, [app(PublishPrecheck::class), app(PublishDispatcher::class)])->makePartial();
    $readiness->shouldReceive('ensurePublishable')->andReturnUsing(fn () => Post::query()->findOrFail($post->id)->delete());
    app()->instance(PostReadiness::class, $readiness);

    ShoutrrrServer::actingAs($user)->tool(PublishPostTool::class, ['post_id' => $post->id, 'confirm' => true])
        ->assertHasErrors(['This post was deleted.']);

    Queue::assertNotPushed(PublishPostTarget::class);
});
