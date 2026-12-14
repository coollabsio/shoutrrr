<?php

declare(strict_types=1);

use App\Dto\Publishing\PublishContext;
use App\Dto\Publishing\PublishResult;
use App\Enums\ErrorKind;
use App\Enums\Platform;
use App\Enums\PostStatus;
use App\Enums\PostTargetStatus;
use App\Enums\WebhookDeliveryStatus;
use App\Enums\WebhookEvent;
use App\Jobs\DeliverWebhook;
use App\Jobs\PublishPostTarget;
use App\Listeners\TriggerSyncPipelines;
use App\Mcp\Servers\ShoutrrrServer;
use App\Mcp\Tools\RetryPostTargetTool;
use App\Models\ConnectedAccount;
use App\Models\ConnectedAccountNativeWatch;
use App\Models\ConnectedAccountSecret;
use App\Models\Post;
use App\Models\PostMedia;
use App\Models\PostTarget;
use App\Models\User;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Models\Workspace;
use App\Notifications\PostPublishedNotification;
use App\Services\NativeRead\ExternalIngestService;
use App\Services\Publishing\PostStatusRollup;
use App\Services\Webhooks\WebhookDispatcher;
use App\Support\PostView;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Support\Testing\Fakes\QueueFake;

beforeEach(function (): void {
    Notification::fake();
    Queue::fake([DeliverWebhook::class]);
});

/**
 * A post being published to one X account per entry of $statuses.
 *
 * @param  list<PostTargetStatus>  $statuses
 * @param  array<string, mixed>  $attributes
 */
function publishingPost(Workspace $workspace, array $statuses, array $attributes = []): Post
{
    $post = Post::factory()->for($workspace)->create(['status' => PostStatus::Publishing, ...$attributes]);

    foreach ($statuses as $status) {
        $account = ConnectedAccount::factory()->for($workspace)->create(['token_expires_at' => now()->addHour()]);
        ConnectedAccountSecret::factory()->create(['connected_account_id' => $account->id, 'access_token' => 'tok']);
        PostTarget::factory()->for($post)->create(['connected_account_id' => $account->id, 'status' => $status]);
    }

    return $post;
}

/** Run every target's publish job; targets listed in $failing are refused by the platform. */
function publishEveryTarget(Post $post, int $failing = 0): void
{
    $targets = $post->targets()->get();
    $refused = $targets->take($failing)->modelKeys();

    bindConnector(fn (PublishContext $context): PublishResult => in_array($context->target->id, $refused, true)
        ? PublishResult::failure(ErrorKind::Validation, 'rejected')
        : PublishResult::success(['111']));

    foreach ($targets as $target) {
        app()->call([new PublishPostTarget($target), 'handle']);
    }
}

/**
 * Call $onPush with every job at the moment it is pushed, keeping $fake off the real queue.
 *
 * @param  list<class-string>  $fake
 */
function spyOnQueuePushes(array $fake, Closure $onPush): void
{
    $queue = Queue::getFacadeRoot();

    Queue::swap(new class(app(), $fake, $queue instanceof QueueFake ? $queue->queue : $queue, $onPush) extends QueueFake
    {
        /** @param list<class-string> $fake */
        public function __construct($app, array $fake, $queue, private readonly Closure $onPush)
        {
            parent::__construct($app, $fake, $queue);
        }

        public function push($job, $data = '', $queue = null)
        {
            ($this->onPush)($job);

            return parent::push($job, $data, $queue);
        }
    });
}

/** @return array<string, mixed> */
function webhookBody(WebhookDelivery $delivery): array
{
    return json_decode($delivery->body, true, flags: JSON_THROW_ON_ERROR);
}

test('a finished post sends one event that matches its result', function (int $failing, string $type): void {
    $this->freezeSecond();
    $workspace = Workspace::factory()->create();
    Webhook::factory()->for($workspace)->create();
    $post = publishingPost($workspace, [PostTargetStatus::Pending, PostTargetStatus::Pending]);
    PostMedia::factory()->for($workspace)->create(['post_id' => $post->id]);

    publishEveryTarget($post, $failing);

    $delivery = WebhookDelivery::query()->sole();
    $view = PostView::make(Post::query()->with(['targets.account', 'media'])->findOrFail($post->id));
    $view['media'] = array_map(
        static fn (array $media): array => Arr::except($media, ['url', 'source_url', 'edit_url', 'source_edit_url']),
        $view['media'],
    );

    expect($delivery->event->value)->toBe($type)
        ->and(webhookBody($delivery))->toBe([
            'type' => $type,
            'timestamp' => now()->toIso8601String(),
            'workspace_id' => $workspace->id,
            'data' => json_decode((string) json_encode($view), true),
        ]);
})->with([
    'all published' => [0, 'post.published'],
    'published and failed' => [1, 'post.partially_published'],
    'all failed' => [2, 'post.failed'],
]);

test('one delivery per subscribed, enabled webhook in the post\'s workspace', function (): void {
    $workspace = Workspace::factory()->create();
    $wanted = Webhook::factory()->for($workspace)->count(2)->create(['events' => ['post.published']]);
    Webhook::factory()->for($workspace)->create(['events' => ['post.failed', 'comment.received']]);
    Webhook::factory()->for($workspace)->off()->create();
    Webhook::factory()->create();

    publishEveryTarget(publishingPost($workspace, [PostTargetStatus::Pending]));

    $deliveries = WebhookDelivery::query()->get();
    expect($deliveries->pluck('webhook_id')->sort()->values()->all())->toBe($wanted->pluck('id')->sort()->values()->all())
        ->and($deliveries->pluck('workspace_id')->unique()->all())->toBe([$workspace->id])
        ->and($deliveries->pluck('status')->unique()->all())->toBe([WebhookDeliveryStatus::Pending]);

    Queue::assertPushed(DeliverWebhook::class, 2);
    foreach ($deliveries as $delivery) {
        Queue::assertPushed(DeliverWebhook::class, fn (DeliverWebhook $job): bool => $job->delivery->is($delivery)
            && $job->runId === $delivery->run_id
            && ! $job->manual);
    }
});

dataset('retry entry points', [
    'web' => [function (): array {
        [$user, $workspace] = ownerActingIn();

        return [$user, $workspace, fn (PostTarget $target) => test()
            ->postJson("/posts/{$target->post_id}/targets/{$target->id}/retry")->assertOk()];
    }],
    'REST' => [function (): array {
        [$user, $workspace, $token] = issuedKey();

        return [$user, $workspace, fn (PostTarget $target) => test()->withToken($token)
            ->postJson("/api/v1/posts/{$target->post_id}/targets/{$target->id}/retry")->assertStatus(202)];
    }],
    'MCP' => [function (): array {
        $user = User::factory()->create();
        $workspace = Workspace::factory()->create();
        $user->forceFill(['current_workspace_id' => $workspace->id])->save();
        bindTokenToWorkspace($user, $workspace);

        return [$user, $workspace, fn (PostTarget $target) => ShoutrrrServer::actingAs($user)->tool(RetryPostTargetTool::class, [
            'post_id' => $target->post_id,
            'target_id' => $target->id,
            'confirm' => true,
        ])->assertOk()];
    }],
]);

test('a retry that settles fires again, even when the job runs inline', function (Closure $entryPoint): void {
    [$user, $workspace, $retry] = $entryPoint();
    Webhook::factory()->for($workspace)->create();
    $post = publishingPost($workspace, [PostTargetStatus::Pending], ['author_id' => $user->id]);
    publishEveryTarget($post, failing: 1);
    bindConnector(PublishResult::success(['111']));

    $retry($post->targets()->sole());

    expect(WebhookDelivery::query()->get()->map(fn (WebhookDelivery $delivery): string => $delivery->event->value)->sort()->values()->all())
        ->toBe(['post.failed', 'post.published'])
        ->and($post->fresh()->status)->toBe(PostStatus::Published);
})->with('retry entry points');

test('a retried post is already publishing when its job is queued', function (Closure $entryPoint): void {
    [$user, $workspace, $retry] = $entryPoint();
    $post = publishingPost($workspace, [PostTargetStatus::Failed], ['author_id' => $user->id, 'status' => PostStatus::Failed]);

    $statuses = [];
    spyOnQueuePushes([PublishPostTarget::class], function (object $job) use ($post, &$statuses): void {
        if ($job instanceof PublishPostTarget) {
            $statuses[] = $post->fresh()->status;
        }
    });

    $retry($post->targets()->sole());

    expect($statuses)->toBe([PostStatus::Publishing]);
})->with('retry entry points');

test('a missed post fires once', function (): void {
    $workspace = Workspace::factory()->create();
    Webhook::factory()->for($workspace)->create();
    $post = Post::factory()->for($workspace)->create(['status' => PostStatus::Scheduled, 'scheduled_at' => now()->subDays(3)]);

    $this->artisan('posts:dispatch-due')->assertExitCode(0);
    $this->artisan('posts:dispatch-due')->assertExitCode(0);

    $body = webhookBody(WebhookDelivery::query()->sole());
    expect($body['type'])->toBe('post.missed')
        ->and($body['data']['id'])->toBe($post->id)
        ->and($body['data']['status'])->toBe('missed');
});

test('imported posts fire nothing', function (): void {
    $workspace = Workspace::factory()->create();
    Webhook::factory()->for($workspace)->create();
    $account = ConnectedAccount::factory()->bluesky()->for($workspace)->create(['token_expires_at' => now()->addHour()]);
    ConnectedAccountSecret::factory()->create(['connected_account_id' => $account->id]);
    ConnectedAccountNativeWatch::create(['connected_account_id' => $account->id, 'workspace_id' => $workspace->id, 'enabled_at' => Date::parse('2026-09-01')]);
    Http::fake(['public.api.bsky.app/*' => Http::response(['feed' => [
        ['post' => ['uri' => 'at://did/1', 'record' => ['text' => 'native hello', 'createdAt' => '2026-09-02T10:00:00Z']]],
    ]])]);

    app(ExternalIngestService::class)->ingest($account);

    expect(Post::query()->where('workspace_id', $workspace->id)->sole()->status)->toBe(PostStatus::Published)
        ->and(WebhookDelivery::query()->count())->toBe(0);
});

test('a fault in the webhook layer leaves publishing untouched', function (Closure $break): void {
    Exceptions::fake();
    $workspace = Workspace::factory()->create();
    Webhook::factory()->for($workspace)->create();
    $post = publishingPost($workspace, [PostTargetStatus::Pending]);
    Queue::fake([DeliverWebhook::class, CallQueuedListener::class]);
    $break();

    publishEveryTarget($post);

    expect($post->targets()->sole()->status)->toBe(PostTargetStatus::Published)
        ->and($post->fresh()->status)->toBe(PostStatus::Published)
        ->and(WebhookDelivery::query()->count())->toBe(0);
    Notification::assertSentTo($post->author, PostPublishedNotification::class);
    Queue::assertPushed(CallQueuedListener::class, fn (CallQueuedListener $job): bool => $job->class === TriggerSyncPipelines::class);
    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'webhooks are broken');
    Exceptions::assertReportedCount(1);
})->with([
    'the dispatcher throws' => [fn () => app()->instance(WebhookDispatcher::class, new class extends WebhookDispatcher
    {
        public function dispatch(...$arguments): void
        {
            throw new RuntimeException('webhooks are broken');
        }
    })],
    'the dispatcher cannot be built' => [fn () => app()->bind(WebhookDispatcher::class, fn () => throw new RuntimeException('webhooks are broken'))],
    'the delivery cannot be saved' => [fn () => WebhookDelivery::creating(fn () => throw new RuntimeException('webhooks are broken'))],
]);

test('a missed post with a broken webhook layer does not stop due posts', function (): void {
    Exceptions::fake();
    $workspace = Workspace::factory()->create();
    app()->bind(WebhookDispatcher::class, fn () => throw new RuntimeException('webhooks are broken'));
    $missed = Post::factory()->for($workspace)->count(2)->create(['status' => PostStatus::Scheduled, 'scheduled_at' => now()->subDays(3)]);
    $due = publishingPost($workspace, [PostTargetStatus::Pending], ['status' => PostStatus::Scheduled, 'scheduled_at' => now()->subMinute()]);
    bindConnector(PublishResult::success(['111']));

    $this->artisan('posts:dispatch-due')->assertExitCode(0);

    expect($missed->map(fn (Post $post): PostStatus => $post->fresh()->status)->all())->toBe([PostStatus::Missed, PostStatus::Missed])
        ->and($due->fresh()->status)->toBe(PostStatus::Published);
    Exceptions::assertReportedCount(3);
});

test('one webhook that cannot be queued does not cost the others their event', function (): void {
    Exceptions::fake();
    $workspace = Workspace::factory()->create();
    [$broken, $working] = Webhook::factory()->for($workspace)->count(2)->create()->sortBy('id')->values()->all();
    WebhookDelivery::creating(function (WebhookDelivery $delivery) use ($broken): void {
        if ($delivery->webhook_id === $broken->id) {
            throw new RuntimeException('webhooks are broken');
        }
    });

    publishEveryTarget(publishingPost($workspace, [PostTargetStatus::Pending]));

    expect(WebhookDelivery::query()->pluck('webhook_id')->all())->toBe([$working->id]);
    Exceptions::assertReportedCount(1);
});

test('a queue outage leaves a failed row, not a stuck one', function (): void {
    Exceptions::fake();
    $workspace = Workspace::factory()->create();
    Webhook::factory()->for($workspace)->create();
    $post = publishingPost($workspace, [PostTargetStatus::Pending]);
    spyOnQueuePushes([], function (object $job): void {
        if ($job instanceof DeliverWebhook) {
            throw new RuntimeException('queue is down');
        }
    });

    publishEveryTarget($post);

    $delivery = WebhookDelivery::query()->sole();
    expect($delivery->status)->toBe(WebhookDeliveryStatus::Failed)
        ->and($delivery->error)->toBe('Could not be queued.')
        ->and($delivery->attempts)->toBe(0)
        ->and($post->fresh()->status)->toBe(PostStatus::Published);
    Notification::assertSentTo($post->author, PostPublishedNotification::class);
    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'queue is down');

    // Resending gives the same row a new run.
    fakeDns(['hooks.example.com' => ['93.184.216.34']]);
    Http::fake(['*' => Http::response('', 200)]);
    $delivery->update(['status' => WebhookDeliveryStatus::Pending, 'run_id' => (string) Str::uuid(), 'error' => null]);
    runWebhookJob(new DeliverWebhook($delivery->fresh(), $delivery->run_id, manual: true));

    expect($delivery->fresh()->status)->toBe(WebhookDeliveryStatus::Delivered);
});

test('a finish inside a transaction sends only after it commits', function (): void {
    $workspace = Workspace::factory()->create();
    Webhook::factory()->for($workspace)->create();
    $settled = publishingPost($workspace, [PostTargetStatus::Published]);
    $rolledBack = publishingPost($workspace, [PostTargetStatus::Published]);
    $rollup = app(PostStatusRollup::class);

    DB::transaction(function () use ($rollup, $settled): void {
        $rollup->recompute($settled);
        expect(WebhookDelivery::query()->count())->toBe(0);
    });
    rescue(fn () => DB::transaction(function () use ($rollup, $rolledBack): void {
        $rollup->recompute($rolledBack);
        throw new RuntimeException('undo');
    }), report: false);

    expect(webhookBody(WebhookDelivery::query()->sole())['data']['id'])->toBe($settled->id);
});

test('the body is frozen', function (): void {
    $workspace = Workspace::factory()->create();
    Webhook::factory()->for($workspace)->create();
    $post = publishingPost($workspace, [PostTargetStatus::Pending], ['base_text' => 'Café at https://example.com/a']);
    publishEveryTarget($post);
    $body = WebhookDelivery::query()->sole()->body;

    $post->fresh()->update(['base_text' => 'edited later']);

    expect($body)->toContain('"base_text":"Café at https://example.com/a"')
        ->and(WebhookDelivery::query()->sole()->body)->toBe($body);

    fakeDns(['hooks.example.com' => ['93.184.216.34']]);
    Http::fake(['*' => Http::response('', 200)]);
    runWebhookJob(Queue::pushed(DeliverWebhook::class)->sole());

    expect(Http::recorded()->sole()[0]->body())->toBe($body);
});

test('media carries no links', function (): void {
    $workspace = Workspace::factory()->create();
    Webhook::factory()->for($workspace)->create();
    $post = publishingPost($workspace, [PostTargetStatus::Pending]);
    $media = PostMedia::factory()->for($workspace)->create(['post_id' => $post->id, 'alt_text' => 'A cat']);

    publishEveryTarget($post);

    expect(webhookBody(WebhookDelivery::query()->sole())['data']['media'])->toBe([[
        'id' => $media->id,
        'mime' => 'image/jpeg',
        'kind' => 'image',
        'duration_seconds' => null,
        'alt_text' => 'A cat',
        'position' => 0,
        'edit_settings' => null,
    ]]);
});

test('the payload is built only when a webhook wants the event', function (): void {
    $workspace = Workspace::factory()->create();
    Webhook::factory()->for($workspace)->create(['events' => ['post.failed']]);
    Webhook::factory()->for($workspace)->off()->create();
    $built = 0;
    $data = function () use (&$built): array {
        $built++;

        return ['id' => 'x'];
    };

    app(WebhookDispatcher::class)->dispatch(WebhookEvent::PostPublished, $workspace->id, $data);
    expect($built)->toBe(0);

    Webhook::factory()->for($workspace)->count(2)->create();
    app(WebhookDispatcher::class)->dispatch(WebhookEvent::PostPublished, $workspace->id, $data);
    expect($built)->toBe(1)
        ->and(WebhookDelivery::query()->count())->toBe(2);
});

test('a webhook never gets an item older than itself', function (): void {
    $workspace = Workspace::factory()->create();
    $older = Webhook::factory()->for($workspace)->create(['created_at' => now()->subDays(2)]);
    Webhook::factory()->for($workspace)->create(['created_at' => now()->subHour()]);

    app(WebhookDispatcher::class)->dispatch(WebhookEvent::CommentReceived, $workspace->id, fn (): array => [], now()->subDay());

    expect(WebhookDelivery::query()->sole()->webhook_id)->toBe($older->id);
});

test('a test event can be queued by hand, with broken characters replaced', function (): void {
    $webhook = Webhook::factory()->create(['events' => ['post.failed']]);

    $delivery = app(WebhookDispatcher::class)->queue($webhook, WebhookEvent::Test, ['message' => "a\xB1b"], manual: true);

    expect($delivery->event)->toBe(WebhookEvent::Test)
        ->and(webhookBody($delivery->fresh())['data'])->toBe(['message' => "a\u{FFFD}b"]);
    Queue::assertPushed(DeliverWebhook::class, fn (DeliverWebhook $job): bool => $job->manual && $job->delivery->is($delivery));
});
