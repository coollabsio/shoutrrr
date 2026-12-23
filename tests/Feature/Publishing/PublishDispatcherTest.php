<?php

use App\Enums\ErrorKind;
use App\Enums\Platform;
use App\Enums\PostStatus;
use App\Enums\PostTargetStatus;
use App\Jobs\PublishPostTarget;
use App\Models\ConnectedAccount;
use App\Models\ConnectedAccountSecret;
use App\Models\Post;
use App\Models\PostTarget;
use App\Services\Publishing\PublishDispatcher;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Testing\Fakes\BusFake;

test('dispatcher fans out one job per non-terminal target', function () {
    Bus::fake();

    $post = Post::factory()->create();
    $pending = PostTarget::factory()->for($post)->create(['status' => PostTargetStatus::Pending->value]);
    PostTarget::factory()->for($post)->create(['status' => PostTargetStatus::Published->value]);

    app(PublishDispatcher::class)->dispatchForPost($post);

    Bus::assertDispatchedTimes(PublishPostTarget::class, 1);
    Bus::assertDispatched(PublishPostTarget::class, fn (PublishPostTarget $job): bool => $job->target->is($pending));
});

test('dispatcher marks a blocked target failed instead of dispatching it', function () {
    Bus::fake();

    $post = Post::factory()->create();
    $blocked = PostTarget::factory()->for($post)->create([
        'platform' => Platform::X->value,
        'sections' => [''],
        'status' => PostTargetStatus::Pending->value,
    ]);

    app(PublishDispatcher::class)->dispatchForPost($post);

    Bus::assertNotDispatched(PublishPostTarget::class);
    $blocked->refresh();
    expect($blocked->status)->toBe(PostTargetStatus::Failed)
        ->and($blocked->error_kind)->toBe(ErrorKind::Validation)
        ->and($blocked->error_message)->not->toBeNull();
    expect($post->refresh()->status)->toBe(PostStatus::Failed);
});

test('dispatcher publishes valid targets and fails only the blocked ones', function () {
    Bus::fake();

    $post = Post::factory()->create();
    $valid = PostTarget::factory()->for($post)->create([
        'platform' => Platform::X->value,
        'sections' => ['hello world'],
        'status' => PostTargetStatus::Pending->value,
    ]);
    $igAccount = ConnectedAccount::factory()->create(['platform' => Platform::Instagram]);
    $blocked = PostTarget::factory()->for($post)->create([
        'connected_account_id' => $igAccount->id,
        'platform' => Platform::Instagram->value,
        'sections' => ['a caption but no media'],
        'status' => PostTargetStatus::Pending->value,
    ]);

    app(PublishDispatcher::class)->dispatchForPost($post);

    Bus::assertDispatchedTimes(PublishPostTarget::class, 1);
    Bus::assertDispatched(PublishPostTarget::class, fn (PublishPostTarget $job): bool => $job->target->is($valid));
    expect($blocked->refresh()->status)->toBe(PostTargetStatus::Failed)
        ->and($blocked->error_kind)->toBe(ErrorKind::Validation);
});

test('every failed target is pending again before the first job is pushed', function () {
    $post = Post::factory()->create(['status' => PostStatus::Publishing]);
    PostTarget::factory()->for($post)->count(2)->failed()->create([
        'next_attempt_at' => now(),
        'attempts' => 3,
        'remote_id' => '111',
        'remote_ids' => ['111'],
        'media_upload_state' => ['polls' => 1],
        'idempotency_key' => 'key',
    ]);
    $skipped = PostTarget::factory()->for($post)->create(['status' => PostTargetStatus::Skipped]);

    $atFirstPush = null;
    Bus::fake();
    Bus::swap(new class(Bus::getFacadeRoot(), function () use ($post, &$atFirstPush): void {
        $atFirstPush ??= $post->targets()->where('status', '!=', 'skipped')->get();
    }) extends BusFake
    {
        public function __construct($bus, private readonly Closure $onDispatch)
        {
            parent::__construct($bus);
        }

        public function dispatch($command)
        {
            ($this->onDispatch)();

            return parent::dispatch($command);
        }
    });

    app(PublishDispatcher::class)->dispatchForPost($post);

    Bus::assertDispatchedTimes(PublishPostTarget::class, 2);
    expect($atFirstPush)->toHaveCount(2)
        ->and($skipped->fresh()->status)->toBe(PostTargetStatus::Skipped);
    foreach ($atFirstPush as $target) {
        expect($target->only(['status', 'error_kind', 'error_message', 'next_attempt_at']))->toBe([
            'status' => PostTargetStatus::Pending,
            'error_kind' => null,
            'error_message' => null,
            'next_attempt_at' => null,
        ])
            // What a half-published thread resumes from.
            ->and($target->only(['attempts', 'remote_id', 'remote_ids', 'media_upload_state', 'idempotency_key']))->toBe([
                'attempts' => 3,
                'remote_id' => '111',
                'remote_ids' => ['111'],
                'media_upload_state' => ['polls' => 1],
                'idempotency_key' => 'key',
            ]);
    }
});

test('publishing a half-published thread again sends only the missing part', function () {
    Http::fake(['https://api.twitter.com/2/tweets' => Http::response(['data' => ['id' => '222']])]);
    $account = ConnectedAccount::factory()->create(['token_expires_at' => now()->addHour()]);
    ConnectedAccountSecret::factory()->create(['connected_account_id' => $account->id, 'access_token' => 'tok']);
    $post = Post::factory()->create(['status' => PostStatus::Publishing]);
    $target = PostTarget::factory()->for($post)->failed()->create([
        'connected_account_id' => $account->id,
        'sections' => ['one', 'two'],
        'remote_id' => '111',
        'remote_ids' => ['111'],
    ]);

    app(PublishDispatcher::class)->dispatchForPost($post);

    $tweets = Http::recorded(fn (Request $request): bool => $request->url() === 'https://api.twitter.com/2/tweets');
    expect($tweets)->toHaveCount(1)
        ->and($tweets->sole()[0]->data())->toBe(['text' => 'two', 'reply' => ['in_reply_to_tweet_id' => '111']])
        ->and($target->fresh()->remote_ids)->toBe(['111', '222'])
        ->and($post->fresh()->status)->toBe(PostStatus::Published);
});

test('a post with nothing to queue does not stay publishing', function (array $statuses, PostStatus $expected) {
    Bus::fake();
    $post = Post::factory()->create(['status' => PostStatus::Publishing]);
    foreach ($statuses as $status) {
        PostTarget::factory()->for($post)->create(['status' => $status]);
    }

    app(PublishDispatcher::class)->dispatchForPost($post);

    Bus::assertNotDispatched(PublishPostTarget::class);
    expect($post->fresh()->status)->toBe($expected);
})->with([
    'all skipped' => [[PostTargetStatus::Skipped, PostTargetStatus::Skipped], PostStatus::Failed],
    'published and skipped' => [[PostTargetStatus::Published, PostTargetStatus::Skipped], PostStatus::Partial],
]);
