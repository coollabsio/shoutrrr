<?php

use App\Enums\Platform;
use App\Enums\PostStatus;
use App\Models\ConnectedAccount;
use App\Models\Post;
use App\Models\PostTarget;
use App\Services\Posts\PostReadiness;
use App\Services\Posts\PublishPrecheck;
use App\Services\Publishing\PublishDispatcher;
use Illuminate\Support\Facades\Queue;

test('rest schedule refuses a post with no targets', function (): void {
    [$user, $workspace, $token] = issuedKey();
    $post = Post::factory()->for($workspace)->create(['author_id' => $user->id]);

    $this->withToken($token)->postJson("/api/v1/posts/{$post->id}/schedule", ['scheduled_at' => now()->addDay()->toIso8601String()])
        ->assertStatus(422)
        ->assertJsonPath('message', 'Select at least one account to publish.')
        ->assertJsonPath('issues', ['no_targets'])
        ->assertJsonPath('blocked', []);

    expect($post->fresh()->status)->toBe(PostStatus::Draft);
});

test('rest schedule refuses a blocked target', function (): void {
    [$user, $workspace, $token] = issuedKey();
    $post = Post::factory()->for($workspace)->create(['author_id' => $user->id]);
    $account = ConnectedAccount::factory()->for($workspace)->create(['platform' => Platform::Instagram->value]);
    PostTarget::factory()->for($post)->create(['connected_account_id' => $account->id, 'platform' => Platform::Instagram->value]);

    $this->withToken($token)->postJson("/api/v1/posts/{$post->id}/schedule", ['scheduled_at' => now()->addDay()->toIso8601String()])
        ->assertStatus(422)
        ->assertJsonPath('message', "Some accounts can't be published yet.")
        ->assertJsonPath('blocked.0.issues', ['media_required']);
});

test('unscheduling a non-publishable post succeeds', function (): void {
    [$user, $workspace, $token] = issuedKey();
    $post = Post::factory()->for($workspace)->create([
        'author_id' => $user->id,
        'status' => PostStatus::Scheduled,
        'scheduled_at' => now()->addDay(),
    ]);

    $this->withToken($token)->postJson("/api/v1/posts/{$post->id}/schedule", ['scheduled_at' => null])
        ->assertOk()
        ->assertJsonPath('post.status', 'draft');
});

test('rest queue refuses a post with no targets', function (): void {
    [$user, $workspace, $token] = issuedKey();
    $post = Post::factory()->for($workspace)->create(['author_id' => $user->id]);

    $this->withToken($token)->postJson("/api/v1/posts/{$post->id}/queue")
        ->assertStatus(422)
        ->assertJsonPath('issues', ['no_targets']);
});

test('rest publish refuses a post with no targets', function (): void {
    Queue::fake();
    [$user, $workspace, $token] = issuedKey();
    $post = Post::factory()->for($workspace)->create(['author_id' => $user->id]);

    $this->withToken($token)->postJson("/api/v1/posts/{$post->id}/publish")
        ->assertStatus(422)
        ->assertJsonPath('issues', ['no_targets']);

    Queue::assertNothingPushed();
});

test('rest publish returns 402 without a subscription', function (): void {
    Queue::fake();
    [$user, $workspace, $token] = issuedKey();
    withoutSubscription($workspace);
    $post = Post::factory()->for($workspace)->create(['author_id' => $user->id]);
    addPublishableTarget($post);

    $this->withToken($token)->postJson("/api/v1/posts/{$post->id}/publish")
        ->assertStatus(402)
        ->assertJsonPath('message', 'Subscribe to publish this post.')
        ->assertJsonPath('billing_url', route('billing.index'));

    Queue::assertNothingPushed();
    expect($post->fresh()->status)->toBe(PostStatus::Draft);
});

test('rest schedule and queue return 402 without a subscription', function (): void {
    [$user, $workspace, $token] = issuedKey();
    withoutSubscription($workspace);
    $post = Post::factory()->for($workspace)->create(['author_id' => $user->id]);
    addPublishableTarget($post);

    $this->withToken($token)->postJson("/api/v1/posts/{$post->id}/schedule", ['scheduled_at' => now()->addDay()->toIso8601String()])
        ->assertStatus(402);
    $this->withToken($token)->postJson("/api/v1/posts/{$post->id}/queue")->assertStatus(402);
});

test('rest unschedule is allowed without a subscription', function (): void {
    [$user, $workspace, $token] = issuedKey();
    withoutSubscription($workspace);
    $post = Post::factory()->for($workspace)->create(['author_id' => $user->id, 'status' => PostStatus::Scheduled, 'scheduled_at' => now()->addDay()]);

    $this->withToken($token)->postJson("/api/v1/posts/{$post->id}/schedule", ['scheduled_at' => null])->assertOk();
});

test('publishing an already published post returns 409 and dispatches nothing', function (string $status): void {
    Queue::fake();
    [$user, $workspace, $token] = issuedKey();
    $post = Post::factory()->for($workspace)->create(['author_id' => $user->id, 'status' => $status]);
    addPublishableTarget($post);

    $this->withToken($token)->postJson("/api/v1/posts/{$post->id}/publish")
        ->assertStatus(409)
        ->assertJsonPath('message', 'This post is already publishing or published.')
        ->assertJsonPath('post.id', $post->id);

    Queue::assertNothingPushed();
})->with(['publishing', 'published']);

test('rest publish refuses when another call publishes or deletes the post first', function (PostStatus $meanwhile, string $message): void {
    Queue::fake();
    [$user, $workspace, $token] = issuedKey();
    $post = Post::factory()->for($workspace)->create(['author_id' => $user->id]);
    addPublishableTarget($post);

    // The other call lands after this one read the post as a draft.
    $readiness = Mockery::mock(PostReadiness::class, [app(PublishPrecheck::class), app(PublishDispatcher::class)])->makePartial();
    $readiness->shouldReceive('ensurePublishable')->andReturnUsing(function () use ($post, $meanwhile): void {
        Post::query()->whereKey($post->id)->toBase()->update(['status' => $meanwhile->value]);
    });
    app()->instance(PostReadiness::class, $readiness);

    $this->withToken($token)->postJson("/api/v1/posts/{$post->id}/publish")
        ->assertStatus(409)
        ->assertJsonPath('message', $message);

    expect($post->fresh()->status)->toBe($meanwhile);
    Queue::assertNothingPushed();
})->with([
    'publishing' => [PostStatus::Publishing, 'This post is already publishing or published.'],
    'deleted' => [PostStatus::Deleted, 'This post was deleted.'],
]);

test('rest publish says the post was deleted when a draft is removed before it is claimed', function (): void {
    Queue::fake();
    [$user, $workspace, $token] = issuedKey();
    $post = Post::factory()->for($workspace)->create(['author_id' => $user->id]);
    addPublishableTarget($post);

    $readiness = Mockery::mock(PostReadiness::class, [app(PublishPrecheck::class), app(PublishDispatcher::class)])->makePartial();
    $readiness->shouldReceive('ensurePublishable')->andReturnUsing(fn () => Post::query()->findOrFail($post->id)->delete());
    app()->instance(PostReadiness::class, $readiness);

    $this->withToken($token)->postJson("/api/v1/posts/{$post->id}/publish")
        ->assertStatus(409)
        ->assertJsonPath('message', 'This post was deleted.');

    Queue::assertNothingPushed();
});

test('a publishable post still schedules and queues', function (): void {
    [$user, $workspace, $token] = issuedKey();
    $post = Post::factory()->for($workspace)->create(['author_id' => $user->id]);
    addPublishableTarget($post);

    $this->withToken($token)->postJson("/api/v1/posts/{$post->id}/schedule", ['scheduled_at' => now()->addDay()->toIso8601String()])
        ->assertOk()
        ->assertJsonPath('post.status', 'scheduled');
});
