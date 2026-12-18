<?php

use App\Enums\Platform;
use App\Enums\PostStatus;
use App\Enums\PostTargetStatus;
use App\Events\PostMissed;
use App\Jobs\PublishPostTarget;
use App\Models\Post;
use App\Models\PostTarget;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

test('it claims due scheduled posts and dispatches their targets', function () {
    Bus::fake();

    $due = Post::factory()->create(['status' => PostStatus::Scheduled, 'scheduled_at' => now()->subMinute()]);
    PostTarget::factory()->for($due)->create();

    $future = Post::factory()->create(['status' => PostStatus::Scheduled, 'scheduled_at' => now()->addHour()]);
    PostTarget::factory()->for($future)->create();

    $this->artisan('posts:dispatch-due')->assertExitCode(0);

    expect($due->refresh()->status)->toBe(PostStatus::Publishing)
        ->and($future->refresh()->status)->toBe(PostStatus::Scheduled);

    Bus::assertDispatchedTimes(PublishPostTarget::class, 1);
});

test('a second immediate run does not re-dispatch a post this command already claimed', function () {
    Bus::fake();

    $due = Post::factory()->create(['status' => PostStatus::Scheduled, 'scheduled_at' => now()->subMinute()]);
    PostTarget::factory()->for($due)->create();

    $this->artisan('posts:dispatch-due')->assertExitCode(0);
    $this->artisan('posts:dispatch-due')->assertExitCode(0);

    expect($due->refresh()->status)->toBe(PostStatus::Publishing);
    Bus::assertDispatchedTimes(PublishPostTarget::class, 1);
});

test('it still dispatches a post overdue within the staleness window', function () {
    Bus::fake();

    // Default window is two days; a one-day-old post is still caught up.
    $late = Post::factory()->create(['status' => PostStatus::Scheduled, 'scheduled_at' => now()->subDay()]);
    PostTarget::factory()->for($late)->create();

    $this->artisan('posts:dispatch-due')->assertExitCode(0);

    expect($late->refresh()->status)->toBe(PostStatus::Publishing);
    Bus::assertDispatchedTimes(PublishPostTarget::class, 1);
});

test('it marks posts overdue beyond the staleness window as missed without dispatching', function () {
    Bus::fake();

    $stale = Post::factory()->create(['status' => PostStatus::Scheduled, 'scheduled_at' => now()->subDays(3)]);
    PostTarget::factory()->for($stale)->create();

    $this->artisan('posts:dispatch-due')->assertExitCode(0);

    expect($stale->refresh()->status)->toBe(PostStatus::Missed);
    Bus::assertNotDispatched(PublishPostTarget::class);
});

test('the staleness window is configurable', function () {
    Bus::fake();
    config(['posts.missed_after_minutes' => 30]);

    $stale = Post::factory()->create(['status' => PostStatus::Scheduled, 'scheduled_at' => now()->subHour()]);
    PostTarget::factory()->for($stale)->create();

    $this->artisan('posts:dispatch-due')->assertExitCode(0);

    expect($stale->refresh()->status)->toBe(PostStatus::Missed);
    Bus::assertNotDispatched(PublishPostTarget::class);
});

test('a scheduled post blocked by the precheck is failed, not dispatched', function () {
    Bus::fake();

    $due = Post::factory()->create(['status' => PostStatus::Scheduled, 'scheduled_at' => now()->subMinute()]);
    $target = PostTarget::factory()->for($due)->create([
        'platform' => Platform::X->value,
        'sections' => [''],
    ]);

    $this->artisan('posts:dispatch-due')->assertExitCode(0);

    Bus::assertNotDispatched(PublishPostTarget::class);
    expect($due->refresh()->status)->toBe(PostStatus::Failed)
        ->and($target->refresh()->status)->toBe(PostTargetStatus::Failed);
});

test('a second run does not double-dispatch an already-publishing post', function () {
    Bus::fake();

    $post = Post::factory()->create(['status' => PostStatus::Publishing, 'scheduled_at' => now()->subMinute()]);
    PostTarget::factory()->for($post)->create();

    $this->artisan('posts:dispatch-due')->assertExitCode(0);

    Bus::assertNotDispatched(PublishPostTarget::class);
});

test('each missed post fires one event, and only missed posts do', function () {
    Bus::fake();
    Event::fake([PostMissed::class]);

    $missed = Post::factory()->count(2)->create(['status' => PostStatus::Scheduled, 'scheduled_at' => now()->subDays(3)]);
    $due = Post::factory()->create(['status' => PostStatus::Scheduled, 'scheduled_at' => now()->subMinute()]);
    PostTarget::factory()->for($due)->create();
    Post::factory()->create(['status' => PostStatus::Missed, 'scheduled_at' => now()->subDays(3)]);
    Post::factory()->create(['status' => PostStatus::Draft, 'scheduled_at' => now()->subDays(3)]);

    $this->artisan('posts:dispatch-due')->assertExitCode(0);
    $this->artisan('posts:dispatch-due')->assertExitCode(0);

    $fired = Event::dispatched(PostMissed::class)->map(fn (array $arguments): Post => $arguments[0]->post);
    expect($fired->pluck('id')->sort()->values()->all())->toBe($missed->pluck('id')->sort()->values()->all())
        ->and($fired->pluck('status')->all())->toBe([PostStatus::Missed, PostStatus::Missed]);
});

test('a post another run already claimed as missed fires nothing here', function () {
    Event::fake([PostMissed::class]);
    $post = Post::factory()->create(['status' => PostStatus::Scheduled, 'scheduled_at' => now()->subDays(3)]);

    // The other run wins between this run's read of the candidates and its claim.
    $raced = false;
    DB::listen(function (QueryExecuted $query) use ($post, &$raced): void {
        if (! $raced && str_starts_with($query->sql, 'select') && str_contains($query->sql, 'scheduled_at')) {
            $raced = true;
            Post::query()->whereKey($post->id)->update(['status' => PostStatus::Missed->value]);
        }
    });

    $this->artisan('posts:dispatch-due')->assertExitCode(0);

    expect($raced)->toBeTrue();
    Event::assertNotDispatched(PostMissed::class);
});

test('a post rescheduled before its claim is not marked missed', function () {
    Event::fake([PostMissed::class]);
    $post = Post::factory()->create(['status' => PostStatus::Scheduled, 'scheduled_at' => now()->subDays(3)]);

    // Someone reschedules it between this run's read of the candidates and its claim.
    $raced = false;
    DB::listen(function (QueryExecuted $query) use ($post, &$raced): void {
        if (! $raced && str_starts_with($query->sql, 'select') && str_contains($query->sql, 'scheduled_at')) {
            $raced = true;
            Post::query()->whereKey($post->id)->update(['scheduled_at' => now()->addDay()]);
        }
    });

    $this->artisan('posts:dispatch-due')->assertExitCode(0);

    expect($raced)->toBeTrue()
        ->and($post->fresh()->status)->toBe(PostStatus::Scheduled);
    Event::assertNotDispatched(PostMissed::class);
});

test('a due post moved to later before its claim is not published early', function () {
    Bus::fake();
    $post = Post::factory()->create(['status' => PostStatus::Scheduled, 'scheduled_at' => now()->subMinute()]);
    PostTarget::factory()->for($post)->create();

    // Someone moves it between this run's read of the due posts and its claim.
    $raced = false;
    DB::listen(function (QueryExecuted $query) use ($post, &$raced): void {
        if (! $raced && str_starts_with($query->sql, 'select') && str_contains($query->sql, 'between')) {
            $raced = true;
            Post::query()->whereKey($post->id)->update(['scheduled_at' => now()->addDay()]);
        }
    });

    $this->artisan('posts:dispatch-due')->assertExitCode(0);

    expect($raced)->toBeTrue()
        ->and($post->fresh()->status)->toBe(PostStatus::Scheduled);
    Bus::assertNotDispatched(PublishPostTarget::class);
});

test('a post due at this very second is published', function () {
    Bus::fake();
    $this->freezeSecond();
    $post = Post::factory()->create(['status' => PostStatus::Scheduled, 'scheduled_at' => now()]);
    PostTarget::factory()->for($post)->create();

    $this->artisan('posts:dispatch-due')->assertExitCode(0);

    expect($post->fresh()->status)->toBe(PostStatus::Publishing);
    Bus::assertDispatchedTimes(PublishPostTarget::class, 1);
});
