<?php

use App\Enums\PostStatus;
use App\Enums\PostTargetStatus;
use App\Events\PostFinished;
use App\Models\Post;
use App\Models\PostTarget;
use App\Services\Publishing\PostStatusRollup;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

function rollupPost(array $statuses): Post
{
    $post = Post::factory()->create(['status' => PostStatus::Publishing, 'published_at' => null]);

    foreach ($statuses as $status) {
        PostTarget::factory()->for($post)->create(['status' => $status->value]);
    }

    return $post;
}

test('all published rolls up to Published and sets published_at', function () {
    $post = rollupPost([PostTargetStatus::Published, PostTargetStatus::Published]);

    app(PostStatusRollup::class)->recompute($post);

    expect($post->refresh()->status)->toBe(PostStatus::Published)
        ->and($post->published_at)->not->toBeNull();
});

test('any still-pending rolls up to Publishing', function () {
    $post = rollupPost([PostTargetStatus::Published, PostTargetStatus::Pending]);

    app(PostStatusRollup::class)->recompute($post);

    expect($post->refresh()->status)->toBe(PostStatus::Publishing)
        ->and($post->published_at)->toBeNull();
});

test('mixed terminal rolls up to Partial and sets published_at', function () {
    $post = rollupPost([PostTargetStatus::Published, PostTargetStatus::Failed]);

    app(PostStatusRollup::class)->recompute($post);

    expect($post->refresh()->status)->toBe(PostStatus::Partial)
        ->and($post->published_at)->not->toBeNull();
});

test('all failed rolls up to Failed', function () {
    $post = rollupPost([PostTargetStatus::Failed, PostTargetStatus::Failed]);

    app(PostStatusRollup::class)->recompute($post);

    expect($post->refresh()->status)->toBe(PostStatus::Failed)
        ->and($post->published_at)->toBeNull();
});

test('all skipped rolls up to Failed', function () {
    $post = rollupPost([PostTargetStatus::Skipped, PostTargetStatus::Skipped]);

    app(PostStatusRollup::class)->recompute($post);

    expect($post->refresh()->status)->toBe(PostStatus::Failed)
        ->and($post->published_at)->toBeNull();
});

test('failed and skipped with nothing published rolls up to Failed', function () {
    $post = rollupPost([PostTargetStatus::Failed, PostTargetStatus::Skipped]);

    app(PostStatusRollup::class)->recompute($post);

    expect($post->refresh()->status)->toBe(PostStatus::Failed)
        ->and($post->published_at)->toBeNull();
});

test('published alongside skipped rolls up to Partial', function () {
    $post = rollupPost([PostTargetStatus::Published, PostTargetStatus::Skipped]);

    app(PostStatusRollup::class)->recompute($post);

    expect($post->refresh()->status)->toBe(PostStatus::Partial)
        ->and($post->published_at)->not->toBeNull();
});

test('failed alongside deleted rolls up to Partial, not Failed', function () {
    $post = rollupPost([PostTargetStatus::Failed, PostTargetStatus::Deleted]);

    app(PostStatusRollup::class)->recompute($post);

    expect($post->refresh()->status)->toBe(PostStatus::Partial)
        ->and($post->published_at)->not->toBeNull();
});

test('finishing fires once even when two stale copies recompute', function () {
    Event::fake([PostFinished::class]);
    $post = rollupPost([PostTargetStatus::Published, PostTargetStatus::Failed]);
    $first = Post::query()->findOrFail($post->id);
    $second = Post::query()->findOrFail($post->id);

    app(PostStatusRollup::class)->recompute($first);
    app(PostStatusRollup::class)->recompute($second);

    Event::assertDispatchedTimes(PostFinished::class, 1);
    Event::assertDispatched(PostFinished::class, fn (PostFinished $event): bool => $event->post->is($post)
        && $event->post->status === PostStatus::Partial);
});

test('still publishing fires nothing', function () {
    Event::fake([PostFinished::class]);

    app(PostStatusRollup::class)->recompute(rollupPost([PostTargetStatus::Published, PostTargetStatus::Pending]));

    Event::assertNotDispatched(PostFinished::class);
});

test('a finished post recomputed again fires nothing', function () {
    Event::fake([PostFinished::class]);
    $post = rollupPost([PostTargetStatus::Published]);
    $post->update(['status' => PostStatus::Partial]);

    app(PostStatusRollup::class)->recompute($post);

    expect($post->fresh()->status)->toBe(PostStatus::Published);
    Event::assertNotDispatched(PostFinished::class);
});

test('a stale copy cannot undo a finished post', function () {
    $this->freezeSecond();
    $post = rollupPost([PostTargetStatus::Published]);
    $stale = Post::query()->findOrFail($post->id);
    app(PostStatusRollup::class)->recompute($post);
    $finishedAt = $post->fresh()->published_at;

    $this->travel(5)->minutes();
    app(PostStatusRollup::class)->recompute($stale);

    expect($post->fresh()->status)->toBe(PostStatus::Published)
        ->and($post->fresh()->published_at->equalTo($finishedAt))->toBeTrue();
});

test('the rollup locks the post with a write before it reads anything', function () {
    $post = rollupPost([PostTargetStatus::Published]);
    $outside = DB::transactionLevel();
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = [strtolower(strtok($query->sql, ' ')), DB::transactionLevel()];
    });

    app(PostStatusRollup::class)->recompute($post);

    expect(array_slice($queries, 0, 4))->toBe([
        ['update', $outside + 1],
        ['select', $outside + 1],
        ['select', $outside + 1],
        ['update', $outside + 1],
    ]);
});

test('a post with no targets left rolls up to Failed', function () {
    Event::fake([PostFinished::class]);
    $post = rollupPost([]);

    app(PostStatusRollup::class)->recompute($post);

    expect($post->fresh()->status)->toBe(PostStatus::Failed)
        ->and($post->fresh()->published_at)->toBeNull();
    Event::assertDispatched(PostFinished::class, fn (PostFinished $event): bool => $event->post->status === PostStatus::Failed);
});

test('a deleted post stays deleted whatever its targets say', function () {
    Event::fake([PostFinished::class]);
    $post = rollupPost([PostTargetStatus::Deleting, PostTargetStatus::Deleted, PostTargetStatus::Failed]);
    $post->forceFill(['status' => PostStatus::Deleted])->save();

    app(PostStatusRollup::class)->recompute($post);

    expect($post->refresh()->status)->toBe(PostStatus::Deleted)
        ->and($post->published_at)->toBeNull();
    Event::assertNotDispatched(PostFinished::class);
});
