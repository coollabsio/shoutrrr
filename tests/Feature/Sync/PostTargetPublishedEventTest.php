<?php

declare(strict_types=1);

use App\Enums\Platform;
use App\Enums\PostFormat;
use App\Enums\PostTargetStatus;
use App\Events\PostTargetPublished;
use App\Listeners\PostFirstComment;
use App\Listeners\TriggerSyncPipelines;
use App\Models\ConnectedAccount;
use App\Models\ConnectedAccountSecret;
use App\Models\Post;
use App\Models\PostTarget;
use App\Services\Sync\SyncFanOutService;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

test('the listener forwards the target to the fan-out service', function () {
    $target = Mockery::mock(PostTarget::class);
    $service = Mockery::mock(SyncFanOutService::class);
    $service->shouldReceive('fanOut')->once()->with($target);

    (new TriggerSyncPipelines($service))->handle(new PostTargetPublished($target));
});

test('the event is registered to the sync listener', function () {
    Event::fake();
    Event::assertListening(PostTargetPublished::class, TriggerSyncPipelines::class);
});

function publishedTarget(Platform $platform, ?string $comment, PostFormat $format = PostFormat::Feed): PostTarget
{
    $account = ConnectedAccount::factory()->create(['platform' => $platform, 'token_expires_at' => now()->addDay()]);
    ConnectedAccountSecret::factory()->create(['connected_account_id' => $account->id]);
    $post = Post::factory()->create(['workspace_id' => $account->workspace_id, 'first_comment' => $comment]);

    return PostTarget::factory()->create([
        'post_id' => $post->id,
        'connected_account_id' => $account->id,
        'platform' => $platform,
        'format' => $format,
        'status' => PostTargetStatus::Published,
        'remote_id' => 'remote-1',
    ]);
}

test('the first comment is posted under the published post', function () {
    Http::fake(['*' => Http::response(['id' => 'comment-1'])]);
    $target = publishedTarget(Platform::Facebook, 'see example.com');

    app(PostFirstComment::class)->handle(new PostTargetPublished($target));

    Http::assertSent(fn ($req) => str_contains($req->url(), 'remote-1/comments') && $req['message'] === 'see example.com');
    expect($target->fresh()->error_message)->toBeNull();
});

test('the first comment is a reply on the text networks', function (Platform $platform, string $endpoint) {
    Http::fake(['*' => Http::response(['id' => 'comment-1', 'uri' => 'at://reply', 'cid' => 'cid-reply', 'value' => [], 'status' => 'FINISHED'])]);
    $target = publishedTarget($platform, 'see example.com');

    app(PostFirstComment::class)->handle(new PostTargetPublished($target));

    Http::assertSent(fn ($req) => str_contains($req->url(), $endpoint));
    expect($target->fresh()->error_message)->toBeNull();
})->with([
    'Bluesky' => [Platform::Bluesky, 'com.atproto.repo.createRecord'],
    'Threads' => [Platform::Threads, 'threads_publish'],
]);

test('a processing first comment is published on a later attempt, not created twice', function () {
    Http::fake([
        '*threads_publish*' => Http::response(['id' => 'comment-1']),
        '*/threads' => Http::response(['id' => 'container-1']),
        '*container-1*' => Http::sequence()->push(['status' => 'IN_PROGRESS'])->push(['status' => 'FINISHED']),
    ]);
    $target = publishedTarget(Platform::Threads, 'see example.com');

    app(PostFirstComment::class)->handle(new PostTargetPublished($target));
    app(PostFirstComment::class)->handle(new PostTargetPublished($target));

    Http::assertSentCount(4);
    expect($target->fresh()->error_message)->toBeNull();
});

test('a failed first comment warns and leaves the target published', function () {
    Http::fake(['*' => Http::response(['error' => ['message' => 'nope']], 403)]);
    $target = publishedTarget(Platform::Facebook, 'see example.com');

    app(PostFirstComment::class)->handle(new PostTargetPublished($target));

    Http::assertSentCount(1);
    expect($target->fresh()->status)->toBe(PostTargetStatus::Published)
        ->and($target->fresh()->error_message)->toContain('first comment failed');
});

test('no first comment is sent without text, platform support or a commentable format', function (Platform $platform, ?string $comment, PostFormat $format) {
    Http::fake();

    app(PostFirstComment::class)->handle(new PostTargetPublished(publishedTarget($platform, $comment, $format)));

    Http::assertNothingSent();
})->with([
    'empty' => [Platform::Facebook, null, PostFormat::Feed],
    'unsupported platform' => [Platform::X, 'hi', PostFormat::Feed],
    'story' => [Platform::Facebook, 'hi', PostFormat::Story],
]);

test('the event is registered to the first comment listener', function () {
    Event::fake();
    Event::assertListening(PostTargetPublished::class, PostFirstComment::class);
});
