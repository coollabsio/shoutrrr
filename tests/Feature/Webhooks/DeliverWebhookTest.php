<?php

declare(strict_types=1);

use App\Dto\Webhooks\WebhookAttempt;
use App\Enums\WebhookDeliveryStatus;
use App\Enums\WebhookDisabledReason;
use App\Enums\WorkspaceRole;
use App\Jobs\DeliverWebhook;
use App\Jobs\Middleware\LimitsWebhookTime;
use App\Jobs\NotifyWebhookDisabled;
use App\Models\User;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Models\Workspace;
use App\Models\WorkspaceMembership;
use App\Notifications\WebhookDisabledNotification;
use App\Services\Webhooks\WebhookHealth;
use App\Support\DnsResolver;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\QueryException;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Queue\Events\JobQueueing;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Support\Testing\Fakes\NotificationFake;

beforeEach(function (): void {
    fakeDns(['hooks.example.com' => ['93.184.216.34'], 'other.example.com' => ['93.184.216.35']]);
    Notification::fake();
    $this->freezeSecond();
});

/**
 * @param  array<string, mixed>  $attributes
 */
function pendingDeliveryFor(Webhook $webhook, array $attributes = []): WebhookDelivery
{
    return WebhookDelivery::factory()->create(['webhook_id' => $webhook->id, ...$attributes]);
}

/** Run the delivery's current run once on a freshly loaded row, as a worker would. */
function runDelivery(WebhookDelivery $delivery, bool $manual = false): DeliverWebhook
{
    $delivery = WebhookDelivery::query()->findOrFail($delivery->id);

    return runWebhookJob(new DeliverWebhook($delivery, $delivery->run_id, $manual));
}

function webhookIsHeld(Webhook $webhook): bool
{
    return RateLimiter::tooManyAttempts(WebhookHealth::holdKey($webhook->id), 3);
}

function holdWebhook(Webhook $webhook): void
{
    RateLimiter::increment(WebhookHealth::holdKey($webhook->id), 600, 3);
}

/**
 * Run a delivery whose DNS lookup outlives the job's time limit: the worker's
 * timeout handler tells the job, then kills the process (here, an exception).
 * The middleware that a killed worker never finishes is left out.
 */
function timeOutDelivery(WebhookDelivery $delivery, bool $manual = false, ?Closure $beforeSignal = null, int $signal = SIGALRM): DeliverWebhook
{
    $delivery = WebhookDelivery::query()->with('webhook')->findOrFail($delivery->id);
    $job = (new DeliverWebhook($delivery, $delivery->run_id, $manual))->withFakeQueueInteractions();

    app()->instance(DnsResolver::class, new class($job, $signal, $beforeSignal) extends DnsResolver
    {
        public function __construct(
            private readonly DeliverWebhook $job,
            private readonly int $signal,
            private readonly ?Closure $beforeSignal,
        ) {}

        public function lookup(string $host): array
        {
            usleep(30_000);

            if ($this->beforeSignal !== null) {
                ($this->beforeSignal)();
            }

            $this->job->interrupted($this->signal);

            throw new LogicException('worker killed');
        }
    });

    try {
        app()->call([$job, 'handle']);
    } catch (LogicException) {
        // The worker is gone. (A manual run catches this itself.)
    }

    return $job;
}

test('a success is recorded', function (): void {
    Http::fake(['*' => Http::response('thanks', 202)]);
    $webhook = Webhook::factory()->failingSince(now()->subDay())->create();
    $delivery = pendingDeliveryFor($webhook, ['attempts' => 1, 'error' => 'Returned HTTP 500.', 'next_attempt_at' => now()]);

    runDelivery($delivery)->assertNotReleased()->assertNotDeleted();

    $delivery->refresh();
    $webhook->refresh();

    expect($delivery->status)->toBe(WebhookDeliveryStatus::Delivered)
        ->and($delivery->attempts)->toBe(2)
        ->and($delivery->response_code)->toBe(202)
        ->and($delivery->response_excerpt)->toBe('thanks')
        ->and($delivery->error)->toBeNull()
        ->and($delivery->duration_ms)->not->toBeNull()
        ->and($delivery->next_attempt_at)->toBeNull()
        ->and($delivery->delivered_at?->equalTo(now()))->toBeTrue()
        ->and($webhook->last_delivered_at?->equalTo(now()))->toBeTrue()
        ->and($webhook->first_failed_at)->toBeNull();
});

test('failures follow the retry schedule', function (): void {
    Http::fake(['*' => Http::response('nope', 500)]);
    $webhook = Webhook::factory()->create();
    $delivery = pendingDeliveryFor($webhook);

    foreach ([1, 5, 30, 120, 360, 720, 1440] as $index => $minutes) {
        $job = runDelivery($delivery)->assertReleased();
        $delivery->refresh();

        expect($job->job->releaseDelay)->toBeGreaterThanOrEqual($minutes * 60)
            ->toBeLessThanOrEqual($minutes * 66)
            ->and($delivery->status)->toBe(WebhookDeliveryStatus::Pending)
            ->and($delivery->attempts)->toBe($index + 1)
            ->and($delivery->response_code)->toBe(500)
            ->and($delivery->response_excerpt)->toBe('nope')
            ->and($delivery->error)->toBe('Returned HTTP 500.')
            ->and($delivery->next_attempt_at?->equalTo(now()->addSeconds($job->job->releaseDelay)))->toBeTrue();

        $this->travel($job->job->releaseDelay)->seconds();
    }

    runDelivery($delivery)->assertNotReleased()->assertDeleted()->assertNotFailed();
    $delivery->refresh();

    expect($delivery->status)->toBe(WebhookDeliveryStatus::Failed)
        ->and($delivery->attempts)->toBe(8)
        ->and($delivery->error)->toBe('Returned HTTP 500.')
        ->and($delivery->next_attempt_at)->toBeNull()
        ->and($webhook->fresh()->first_failed_at)->not->toBeNull()
        ->and($webhook->fresh()->isEnabled())->toBeTrue();
});

test('Retry-After wins when longer', function (string $retryAfter, int $seconds): void {
    Http::fake(['*' => Http::response('', 429, ['Retry-After' => $retryAfter])]);

    runDelivery(pendingDeliveryFor(Webhook::factory()->create()))->assertReleased($seconds);
})->with([
    'longer than the schedule' => ['3600', 3600],
    'rounded up to whole minutes' => ['61', 120],
    'shorter than the schedule' => ['5', 60],
]);

test('gives up after three days even with few attempts', function (): void {
    Http::fake(['*' => Http::response('', 500)]);
    // The 4th try failed, so the next one is 2 hours away: past the limit.
    $late = pendingDeliveryFor(Webhook::factory()->create(), ['attempts' => 3, 'created_at' => now()->subDays(3)->addHour()]);
    // Here the next try is 5 minutes away: still inside it.
    $inTime = pendingDeliveryFor(Webhook::factory()->create(), ['attempts' => 1, 'created_at' => now()->subDays(3)->addHour()]);

    runDelivery($late)->assertDeleted()->assertNotReleased();
    runDelivery($inTime)->assertReleased(300);

    expect($late->fresh()->status)->toBe(WebhookDeliveryStatus::Failed)
        ->and($late->fresh()->attempts)->toBe(4)
        ->and($late->fresh()->error)->toBe('Returned HTTP 500.')
        ->and($inTime->fresh()->status)->toBe(WebhookDeliveryStatus::Pending);
});

test('a Retry-After past the three-day limit gives up', function (): void {
    Http::fake(['*' => Http::response('', 503, ['Retry-After' => '7200'])]);
    $delivery = pendingDeliveryFor(Webhook::factory()->create(), ['created_at' => now()->subDays(3)->addHour()]);

    runDelivery($delivery)->assertDeleted()->assertNotReleased();

    expect($delivery->fresh()->status)->toBe(WebhookDeliveryStatus::Failed);
});

test('a held delivery still gives up at three days', function (): void {
    Http::fake();
    $webhook = Webhook::factory()->create();
    holdWebhook($webhook);
    $delivery = pendingDeliveryFor($webhook, ['created_at' => now()->subDays(3)->subMinute(), 'next_attempt_at' => now()]);

    runDelivery($delivery)->assertNotReleased();

    Http::assertNothingSent();
    expect($delivery->fresh()->status)->toBe(WebhookDeliveryStatus::Failed)
        ->and($delivery->fresh()->error)->toBe('Gave up after 3 days.')
        ->and($delivery->fresh()->next_attempt_at)->toBeNull()
        ->and($delivery->fresh()->attempts)->toBe(0)
        ->and(webhookIsHeld($webhook))->toBeTrue();
});

test('a leftover job does not lift the hold', function (): void {
    Http::fake();
    $webhook = Webhook::factory()->create();
    $delivery = pendingDeliveryFor($webhook);
    $leftover = new DeliverWebhook($delivery, (string) Str::uuid());
    $settled = WebhookDelivery::factory()->delivered()->create(['webhook_id' => $webhook->id]);

    // Two failures so far: the hold is still filling up, so nothing else stops these jobs.
    RateLimiter::increment(WebhookHealth::holdKey($webhook->id), 600, 2);
    runWebhookJob($leftover)->assertNotReleased();
    runDelivery($settled)->assertNotReleased();
    expect(RateLimiter::attempts(WebhookHealth::holdKey($webhook->id)))->toBe(2);

    RateLimiter::hit(WebhookHealth::holdKey($webhook->id), 600);
    runWebhookJob($leftover)->assertNotReleased();

    Http::assertNothingSent();
    expect(webhookIsHeld($webhook))->toBeTrue()
        ->and($delivery->fresh()->status)->toBe(WebhookDeliveryStatus::Pending);
});

test("three failures hold the webhook's other deliveries", function (): void {
    Http::fake(['*' => Http::response('', 500)]);
    $webhook = Webhook::factory()->create();

    foreach (range(1, 3) as $ignored) {
        runDelivery(pendingDeliveryFor($webhook))->assertReleased(60);
    }

    $held = pendingDeliveryFor($webhook);
    runDelivery($held)->assertReleased(603);

    Http::assertSentCount(3);
    expect($held->fresh()->attempts)->toBe(0)
        ->and($held->fresh()->status)->toBe(WebhookDeliveryStatus::Pending);
});

test('giving up counts for the hold', function (): void {
    Http::fake(['*' => Http::response('', 500)]);
    $webhook = Webhook::factory()->create();

    foreach (range(1, 3) as $ignored) {
        runDelivery(pendingDeliveryFor($webhook, ['attempts' => 7]))->assertDeleted();
    }

    expect(webhookIsHeld($webhook))->toBeTrue();
});

test('a hold on one webhook leaves another alone', function (): void {
    Http::fake(['*' => Http::response('', 200)]);
    holdWebhook(Webhook::factory()->create());
    $other = pendingDeliveryFor(Webhook::factory()->create(['url' => 'https://other.example.com/in']));

    runDelivery($other)->assertNotReleased();

    expect($other->fresh()->status)->toBe(WebhookDeliveryStatus::Delivered);
});

test('a success clears the hold count', function (): void {
    Http::fakeSequence()->pushStatus(500)->pushStatus(500)->pushStatus(200)->pushStatus(500)->pushStatus(500)->pushStatus(200);
    $webhook = Webhook::factory()->create();

    foreach (range(1, 5) as $ignored) {
        runDelivery(pendingDeliveryFor($webhook));
    }

    $next = pendingDeliveryFor($webhook);
    runDelivery($next)->assertNotReleased();

    Http::assertSentCount(6);
    expect($next->fresh()->status)->toBe(WebhookDeliveryStatus::Delivered);
});

test('the time cap puts jobs back without using an attempt', function (Closure $key, int $milliseconds, bool $manual): void {
    Http::fake();
    $webhook = Webhook::factory()->create();
    $delivery = pendingDeliveryFor($webhook);

    RateLimiter::increment($key($webhook), 60, $milliseconds);
    $job = runDelivery($delivery, $manual)->assertReleased();

    Http::assertNothingSent();
    expect($job->job->releaseDelay)->toBeGreaterThan(60)->toBeLessThanOrEqual(180)
        ->and($delivery->fresh()->attempts)->toBe(0)
        ->and($delivery->fresh()->status)->toBe(WebhookDeliveryStatus::Pending);
})->with([
    'one webhook' => [fn (Webhook $webhook): string => LimitsWebhookTime::webhookKey($webhook->id), 10_000],
    'the whole instance' => [fn (): string => LimitsWebhookTime::INSTANCE_KEY, 30_000],
])->with(['automatic' => false, 'manual' => true]);

test('the time cap counts the full duration of every attempt', function (int $status, bool $manual): void {
    Http::fake(function () use ($status) {
        usleep(30_000);

        return Http::response('', $status);
    });
    $webhook = Webhook::factory()->create();
    $delivery = pendingDeliveryFor($webhook);

    runDelivery($delivery, $manual);

    $duration = $delivery->fresh()->duration_ms;
    expect($duration)->toBeGreaterThanOrEqual(30)
        ->and(RateLimiter::attempts(LimitsWebhookTime::webhookKey($webhook->id)))->toBeGreaterThanOrEqual($duration)
        ->and(RateLimiter::attempts(LimitsWebhookTime::INSTANCE_KEY))->toBeGreaterThanOrEqual($duration);
})->with([200, 500])->with(['automatic' => false, 'manual' => true]);

test('a run killed by the time limit counts as a failed attempt', function (): void {
    Queue::fake();
    $webhook = Webhook::factory()->create();
    $delivery = pendingDeliveryFor($webhook, ['attempts' => 2]);

    timeOutDelivery($delivery)->assertDeleted()->assertNotReleased()->assertNotFailed();

    $delivery->refresh();
    $delay = (int) now()->diffInSeconds($delivery->next_attempt_at);

    expect($delivery->status)->toBe(WebhookDeliveryStatus::Pending)
        ->and($delivery->attempts)->toBe(3)
        ->and($delivery->error)->toBe('The receiver took too long.')
        ->and($delivery->response_code)->toBeNull()
        ->and($delivery->duration_ms)->toBeGreaterThanOrEqual(30)
        ->and($delay)->toBeGreaterThanOrEqual(30 * 60)->toBeLessThanOrEqual(33 * 60)
        ->and($webhook->fresh()->first_failed_at?->equalTo(now()))->toBeTrue()
        ->and(RateLimiter::attempts(WebhookHealth::holdKey($webhook->id)))->toBe(1)
        ->and(RateLimiter::attempts(LimitsWebhookTime::webhookKey($webhook->id)))->toBe($delivery->duration_ms)
        ->and(RateLimiter::attempts(LimitsWebhookTime::INSTANCE_KEY))->toBe($delivery->duration_ms);

    // A new job, because the worker would count a third timeout of the same one as a failed job.
    Queue::assertPushedTimes(DeliverWebhook::class, 1);
    Queue::assertPushed(DeliverWebhook::class, fn (DeliverWebhook $next): bool => $next->delivery->is($delivery)
        && $next->runId === $delivery->run_id
        && ! $next->manual
        && $next->delay === $delay);
});

test('a run killed by the time limit can be the last one', function (array $attributes): void {
    Queue::fake();
    $webhook = Webhook::factory()->create();
    $delivery = pendingDeliveryFor($webhook, $attributes);

    timeOutDelivery($delivery)->assertDeleted();

    Queue::assertNothingPushed();
    expect($delivery->fresh()->status)->toBe(WebhookDeliveryStatus::Failed)
        ->and($delivery->fresh()->error)->toBe('The receiver took too long.')
        ->and($delivery->fresh()->next_attempt_at)->toBeNull()
        ->and(RateLimiter::attempts(WebhookHealth::holdKey($webhook->id)))->toBe(1);
})->with([
    'the 8th attempt' => [['attempts' => 7]],
    'the next try is past three days' => [fn (): array => ['attempts' => 3, 'created_at' => now()->subDays(3)->addHour()]],
]);

test('a run killed by the time limit can switch the webhook off', function (): void {
    Queue::fake();
    $webhook = Webhook::factory()->failingSince(now()->subDays(5)->subMinute())->create();
    $delivery = pendingDeliveryFor($webhook);

    timeOutDelivery($delivery)->assertDeleted();

    Queue::assertNotPushed(DeliverWebhook::class);
    Queue::assertPushed(NotifyWebhookDisabled::class, fn (NotifyWebhookDisabled $job): bool => $job->webhookId === $webhook->id && $job->reason === WebhookDisabledReason::Failing);
    expect($webhook->fresh()->disabled_reason)->toBe(WebhookDisabledReason::Failing)
        ->and($delivery->fresh()->status)->toBe(WebhookDeliveryStatus::Failed);
});

test('a manual run killed by the time limit ends failed and is charged', function (): void {
    Queue::fake();
    $webhook = Webhook::factory()->create();
    $delivery = pendingDeliveryFor($webhook);

    timeOutDelivery($delivery, manual: true)->assertDeleted()->assertNotReleased();

    Queue::assertNothingPushed();
    $delivery->refresh();
    expect($delivery->status)->toBe(WebhookDeliveryStatus::Failed)
        ->and($delivery->attempts)->toBe(1)
        ->and($delivery->error)->toBe('The receiver took too long.')
        ->and($webhook->fresh()->first_failed_at)->toBeNull()
        ->and(RateLimiter::attempts(WebhookHealth::holdKey($webhook->id)))->toBe(0)
        ->and(RateLimiter::attempts(LimitsWebhookTime::webhookKey($webhook->id)))->toBe($delivery->duration_ms)
        ->and(RateLimiter::attempts(LimitsWebhookTime::INSTANCE_KEY))->toBe($delivery->duration_ms);
});

test('a killed run leaves a delivery that was resent meanwhile alone', function (): void {
    Queue::fake();
    $webhook = Webhook::factory()->create();
    $delivery = pendingDeliveryFor($webhook);
    $newRun = (string) Str::uuid();

    // The old job stays reserved; when it comes back its run_id no longer matches.
    timeOutDelivery($delivery, beforeSignal: fn () => WebhookDelivery::query()->whereKey($delivery->id)->update(['run_id' => $newRun]))
        ->assertNotReleased();

    Queue::assertNothingPushed();
    expect($delivery->fresh()->status)->toBe(WebhookDeliveryStatus::Pending)
        ->and($delivery->fresh()->attempts)->toBe(0)
        ->and($webhook->fresh()->first_failed_at)->toBeNull();
});

test('a worker asked to stop finishes the send', function (): void {
    Queue::fake();
    $webhook = Webhook::factory()->create();
    $delivery = pendingDeliveryFor($webhook);

    timeOutDelivery($delivery, signal: SIGTERM)->assertNotDeleted()->assertNotReleased();

    Queue::assertNothingPushed();
    expect($delivery->fresh()->attempts)->toBe(0)
        ->and(RateLimiter::attempts(WebhookHealth::holdKey($webhook->id)))->toBe(0);
});

test('a time limit hit after the job was put back changes nothing', function (): void {
    Http::fake(['*' => Http::response('', 500)]);
    Queue::fake();
    $delivery = pendingDeliveryFor(Webhook::factory()->create());
    $job = runDelivery($delivery)->assertReleased(60);

    $job->interrupted(SIGALRM);

    Queue::assertNothingPushed();
    $job->assertNotDeleted();
    expect($delivery->fresh()->attempts)->toBe(1);
});

test('a fault while updating the webhook keeps the retry schedule', function (): void {
    Exceptions::fake();
    Http::fake(['*' => Http::response('', 500)]);
    $fault = new RuntimeException('database is locked');
    $this->mock(WebhookHealth::class)->shouldReceive('failed')->once()->andThrow($fault);
    $delivery = pendingDeliveryFor(Webhook::factory()->create(), ['attempts' => 3]);

    $job = runDelivery($delivery)->assertReleased();

    Exceptions::assertReported(fn (RuntimeException $e): bool => $e === $fault);
    expect($job->job->releaseDelay)->toBeGreaterThanOrEqual(120 * 60)
        ->and($delivery->fresh()->next_attempt_at?->equalTo(now()->addSeconds($job->job->releaseDelay)))->toBeTrue();
});

test('WEBHOOKS_TIMEOUT stays between 1 and 10 seconds, leaving room for a slow DNS lookup in the 20-second job', function (?string $value, int $seconds): void {
    $before = $_SERVER['WEBHOOKS_TIMEOUT'] ?? null;

    try {
        $_SERVER['WEBHOOKS_TIMEOUT'] = $value;
        expect((require config_path('webhooks.php'))['timeout'])->toBe($seconds);
    } finally {
        if ($before === null) {
            unset($_SERVER['WEBHOOKS_TIMEOUT']);
        } else {
            $_SERVER['WEBHOOKS_TIMEOUT'] = $before;
        }
    }
})->with([
    'too long' => ['60', 10],
    'past the maximum' => ['15', 10],
    'the maximum' => ['10', 10],
    'in range' => ['7', 7],
    'zero' => ['0', 1],
    'negative' => ['-5', 1],
]);

test('410 turns the webhook off', function (): void {
    Http::fake(['*' => Http::response('', 410)]);
    $owner = User::factory()->create();
    $creator = User::factory()->create();
    $workspace = Workspace::factory()->create(['owner_id' => $owner->id]);
    WorkspaceMembership::factory()->create(['workspace_id' => $workspace->id, 'user_id' => $creator->id, 'role' => WorkspaceRole::Admin]);
    $bystander = WorkspaceMembership::factory()->create(['workspace_id' => $workspace->id])->user_id;
    $webhook = Webhook::factory()->create(['workspace_id' => $workspace->id, 'created_by_user_id' => $creator->id, 'name' => 'Zap']);
    $delivery = pendingDeliveryFor($webhook);
    $waiting = pendingDeliveryFor($webhook, ['next_attempt_at' => now()->addHour()]);
    $delivered = WebhookDelivery::factory()->delivered()->create(['webhook_id' => $webhook->id]);
    $elsewhere = pendingDeliveryFor(Webhook::factory()->create());

    runDelivery($delivery)->assertDeleted()->assertNotReleased();

    expect($webhook->fresh()->disabled_reason)->toBe(WebhookDisabledReason::Gone)
        ->and($webhook->fresh()->isEnabled())->toBeFalse()
        ->and($delivery->fresh()->status)->toBe(WebhookDeliveryStatus::Failed)
        ->and($delivery->fresh()->error)->toBe('Returned HTTP 410.')
        ->and($waiting->fresh()->status)->toBe(WebhookDeliveryStatus::Failed)
        ->and($waiting->fresh()->error)->toBe('The webhook was turned off.')
        ->and($waiting->fresh()->next_attempt_at)->toBeNull()
        ->and($delivered->fresh()->status)->toBe(WebhookDeliveryStatus::Delivered)
        ->and($elsewhere->fresh()->status)->toBe(WebhookDeliveryStatus::Pending);

    Notification::assertSentTimes(WebhookDisabledNotification::class, 2);
    Notification::assertNotSentTo(User::query()->findOrFail($bystander), WebhookDisabledNotification::class);
    Notification::assertSentTo([$owner, $creator], function (WebhookDisabledNotification $notification, array $channels) use ($owner, $workspace): bool {
        $mail = $notification->toMail($owner);

        return $channels === ['database', 'mail']
            && $notification->toArray($owner) === [
                'event' => 'webhook_disabled',
                'title' => 'Webhook turned off',
                'body' => '"Zap" was turned off because the receiver said it no longer wants events.',
                'href' => url('/settings/workspace/webhooks'),
                'icon' => 'webhook',
                'workspace_id' => $workspace->id,
            ]
            && $mail->subject === 'Webhook turned off'
            && $mail->introLines === ['"Zap" was turned off because the receiver said it no longer wants events.']
            && $mail->actionUrl === url('/settings/workspace/webhooks');
    });
});

test('five days of failure turns it off', function (): void {
    Http::fake(['*' => Http::response('', 500)]);
    $owner = User::factory()->create();
    $workspace = Workspace::factory()->create(['owner_id' => $owner->id]);
    WorkspaceMembership::factory()->create(['workspace_id' => $workspace->id, 'user_id' => $owner->id, 'role' => WorkspaceRole::Owner]);
    $webhook = Webhook::factory()->failingSince(now()->subDays(5)->subMinute())
        ->create(['workspace_id' => $workspace->id, 'created_by_user_id' => $owner->id, 'name' => 'Zap']);
    $delivery = pendingDeliveryFor($webhook);

    runDelivery($delivery)->assertDeleted()->assertNotReleased();

    expect($webhook->fresh()->disabled_reason)->toBe(WebhookDisabledReason::Failing)
        ->and($delivery->fresh()->status)->toBe(WebhookDeliveryStatus::Failed)
        ->and($delivery->fresh()->response_code)->toBe(500)
        ->and($delivery->fresh()->error)->toBe('The webhook was turned off.')
        ->and($delivery->fresh()->next_attempt_at)->toBeNull();

    Notification::assertSentTimes(WebhookDisabledNotification::class, 1);
    Notification::assertSentTo($owner, fn (WebhookDisabledNotification $notification): bool => $notification->toArray($owner)['body'] === '"Zap" was turned off after failing for 5 days.');
});

test('the owner is still told a webhook was turned off when the first try to tell them fails', function (): void {
    config(['queue.default' => 'database']);
    Exceptions::fake();
    Http::fake(['*' => Http::response('', 500)]);
    $notifications = new class extends NotificationFake
    {
        public int $faults = 1;

        public function send($notifiables, $notification): void
        {
            if ($this->faults-- > 0) {
                throw new RuntimeException('The queue is down.');
            }

            parent::send($notifiables, $notification);
        }
    };
    Notification::swap($notifications);
    $webhook = Webhook::factory()->failingSince(now()->subDays(5)->subMinute())->create(['name' => 'Zap']);

    runDelivery(pendingDeliveryFor($webhook));
    foreach (range(1, 3) as $ignored) {
        Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0]);
        $this->travel(1)->hour();
    }

    expect($webhook->fresh()->disabled_reason)->toBe(WebhookDisabledReason::Failing)
        ->and($notifications->faults)->toBeLessThan(0);
    $notifications->assertSentTimes(WebhookDisabledNotification::class, 1);
    $notifications->assertSentTo($webhook->workspace->owner, WebhookDisabledNotification::class);
});

test('on a queue apart from the database the notice is queued only once the switch-off is committed', function (): void {
    Http::fake(['*' => Http::response('', 500)]);
    $notifications = new class extends NotificationFake
    {
        /** @var list<int> */
        public array $levels = [];

        public function send($notifiables, $notification): void
        {
            $this->levels[] = DB::transactionLevel();
            parent::send($notifiables, $notification);
        }
    };
    Notification::swap($notifications);
    $webhook = Webhook::factory()->failingSince(now()->subDays(5)->subMinute())->create();

    runDelivery(pendingDeliveryFor($webhook));

    expect($notifications->levels)->toBe([1]);
});

test('on the database queue of the app the notice is queued in the switch-off transaction', function (): void {
    config(['queue.default' => 'database']);
    Http::fake(['*' => Http::response('', 500)]);
    $levels = [];
    Event::listen(JobQueued::class, function (JobQueued $event) use (&$levels): void {
        if ($event->job instanceof NotifyWebhookDisabled) {
            $levels[] = DB::transactionLevel();
        }
    });
    $webhook = Webhook::factory()->failingSince(now()->subDays(5)->subMinute())->create();

    runDelivery(pendingDeliveryFor($webhook));

    expect($levels)->toBe([2]);
});

test('a queue that refuses the notice after the switch-off leaves the webhook off and reports it', function (): void {
    config([
        'database.connections.elsewhere' => ['driver' => 'sqlite', 'database' => storage_path('framework/testing/missing/queue.sqlite')],
        'queue.default' => 'database',
        'queue.connections.database.connection' => 'elsewhere',
    ]);
    Exceptions::fake();
    Http::fake(['*' => Http::response('', 500)]);
    $levels = [];
    Event::listen(JobQueueing::class, function (JobQueueing $event) use (&$levels): void {
        $levels[] = DB::transactionLevel();
    });
    $webhook = Webhook::factory()->failingSince(now()->subDays(5)->subMinute())->create();

    runDelivery(pendingDeliveryFor($webhook));

    expect($levels)->toBe([1])
        ->and($webhook->fresh()->disabled_reason)->toBe(WebhookDisabledReason::Failing);
    Exceptions::assertReported(fn (QueryException $e): bool => $e->getConnectionName() === 'elsewhere');
});

test('a creator who can no longer manage webhooks is not told one was turned off', function (): void {
    $owner = User::factory()->create();
    $workspace = Workspace::factory()->create(['owner_id' => $owner->id]);
    $demoted = WorkspaceMembership::factory()->create(['workspace_id' => $workspace->id, 'role' => WorkspaceRole::Member])->user;
    $webhook = Webhook::factory()->create(['workspace_id' => $workspace->id, 'created_by_user_id' => $demoted->id, 'disabled_at' => now(), 'disabled_reason' => WebhookDisabledReason::Gone]);

    (new NotifyWebhookDisabled($webhook->id, WebhookDisabledReason::Gone))->handle();

    Notification::assertSentTo($owner, WebhookDisabledNotification::class);
    Notification::assertNotSentTo($demoted, WebhookDisabledNotification::class);
});

test('when the queue drops one notice of a turned-off webhook, no one is told twice', function (): void {
    config(['queue.default' => 'database']);
    Notification::swap(new ChannelManager(app()));
    Http::fake(['*' => Http::response('', 500)]);
    $webhook = Webhook::factory()->failingSince(now()->subDays(5)->subMinute())->create();
    $creator = WorkspaceMembership::factory()->create(['workspace_id' => $webhook->workspace_id, 'role' => WorkspaceRole::Admin])->user;
    $webhook->forceFill(['created_by_user_id' => $creator->id])->save();
    $pushes = 0;
    DB::beforeExecuting(function (string $sql, array $bindings) use (&$pushes): void {
        if (str_starts_with(unquotedSql($sql), 'insert into jobs') && str_contains(implode(' ', array_map(strval(...), $bindings)), 'SendQueuedNotifications') && ++$pushes === 2) {
            throw new RuntimeException('The queue is down.');
        }
    });

    runDelivery(pendingDeliveryFor($webhook));
    // One job per call: a longer run stops after any job once this process is past the worker's memory limit.
    foreach (range(1, 10) as $ignored) {
        Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0]);
        $this->travel(1)->hour();
    }

    expect(DB::table('jobs')->count())->toBe(0)
        ->and($pushes)->toBeGreaterThan(2)
        ->and(DB::table('notifications')->where('type', WebhookDisabledNotification::class)->pluck('notifiable_id')->sort()->values()->all())
        ->toBe(collect([$webhook->workspace->owner_id, $creator->id])->sort()->values()->all());
});

test('no one is told a webhook was turned off once it is back on or off for another reason', function (?WebhookDisabledReason $now): void {
    $webhook = Webhook::factory()->create(['disabled_at' => $now === null ? null : now(), 'disabled_reason' => $now]);

    (new NotifyWebhookDisabled($webhook->id, WebhookDisabledReason::Failing))->handle();

    Notification::assertNothingSent();
})->with([
    'back on' => [null],
    'turned off by hand since' => [WebhookDisabledReason::Manual],
]);

test('four days of failure leaves it on', function (): void {
    Http::fake(['*' => Http::response('', 500)]);
    $since = now()->subDays(4);
    $webhook = Webhook::factory()->failingSince($since)->create();

    runDelivery(pendingDeliveryFor($webhook))->assertReleased();

    expect($webhook->fresh()->isEnabled())->toBeTrue()
        ->and($webhook->fresh()->first_failed_at?->equalTo($since))->toBeTrue();
    Notification::assertNothingSent();
});

test('a creator who left the workspace is not told', function (): void {
    $webhook = Webhook::factory()->create();

    app(WebhookHealth::class)->disable($webhook, WebhookDisabledReason::Failing);

    Notification::assertSentTimes(WebhookDisabledNotification::class, 1);
    Notification::assertSentTo($webhook->workspace->owner, WebhookDisabledNotification::class);
});

test('turning a webhook off by hand notifies nobody', function (): void {
    $webhook = Webhook::factory()->create();
    $delivery = pendingDeliveryFor($webhook);

    app(WebhookHealth::class)->disable($webhook, WebhookDisabledReason::Manual);

    expect($webhook->isEnabled())->toBeFalse()
        ->and($webhook->fresh()->disabled_reason)->toBe(WebhookDisabledReason::Manual)
        ->and($delivery->fresh()->error)->toBe('The webhook was turned off.');
    Notification::assertNothingSent();
});

test('two workers switching a webhook off at once notify once', function (): void {
    $webhook = Webhook::factory()->create();
    $stale = $webhook->fresh();

    app(WebhookHealth::class)->disable($webhook, WebhookDisabledReason::Gone);
    app(WebhookHealth::class)->disable($stale, WebhookDisabledReason::Failing);

    expect($webhook->fresh()->disabled_reason)->toBe(WebhookDisabledReason::Gone);
    Notification::assertSentTimes(WebhookDisabledNotification::class, 1);
});

test('a success that lands first stops the five-day switch-off', function (): void {
    $webhook = Webhook::factory()->failingSince(now()->subDays(6))->create();
    $stale = $webhook->fresh();

    app(WebhookHealth::class)->succeeded($webhook);
    app(WebhookHealth::class)->failed($stale, new WebhookAttempt(500, null, 'Returned HTTP 500.', 5));

    expect($webhook->fresh()->isEnabled())->toBeTrue()
        ->and($webhook->fresh()->first_failed_at?->equalTo(now()))->toBeTrue();
    Notification::assertNothingSent();
});

test('switching off starts with a write, so it cannot deadlock on SQLite', function (): void {
    $webhook = Webhook::factory()->create();
    pendingDeliveryFor($webhook);
    DB::enableQueryLog();

    app(WebhookHealth::class)->disable($webhook, WebhookDisabledReason::Manual);

    expect(unquotedSql(collect(DB::getQueryLog())->pluck('query')->first()))->toStartWith('update webhooks');
});

test('a job from before the webhook was turned off never sends', function (): void {
    Http::fake();
    $webhook = Webhook::factory()->create();
    $delivery = pendingDeliveryFor($webhook);
    $job = new DeliverWebhook($delivery, $delivery->run_id);

    app(WebhookHealth::class)->disable($webhook, WebhookDisabledReason::Manual);
    $webhook->forceFill(['disabled_at' => null, 'disabled_reason' => null])->save();
    runWebhookJob($job)->assertNotReleased();

    Http::assertNothingSent();
    expect($delivery->fresh()->status)->toBe(WebhookDeliveryStatus::Failed);
});

test('a delivery queued while its webhook was being turned off ends failed', function (): void {
    Http::fake();
    $delivery = pendingDeliveryFor(Webhook::factory()->off()->create());

    runDelivery($delivery)->assertNotReleased();

    Http::assertNothingSent();
    expect($delivery->fresh()->status)->toBe(WebhookDeliveryStatus::Failed)
        ->and($delivery->fresh()->error)->toBe('The webhook was turned off.');
});

test('a manual run ignores the hold and never retries', function (): void {
    Http::fakeSequence()->pushStatus(500)->pushStatus(410)->pushStatus(200);
    $webhook = Webhook::factory()->create();
    holdWebhook($webhook);
    // Older than the 3-day limit, which a manual run ignores too.
    $delivery = pendingDeliveryFor($webhook, ['attempts' => 8, 'created_at' => now()->subDays(10)]);

    runDelivery($delivery, manual: true)->assertNotReleased()->assertNotFailed();

    expect($delivery->fresh()->status)->toBe(WebhookDeliveryStatus::Failed)
        ->and($delivery->fresh()->attempts)->toBe(9)
        ->and($delivery->fresh()->error)->toBe('Returned HTTP 500.')
        ->and($webhook->fresh()->first_failed_at)->toBeNull()
        ->and(webhookIsHeld($webhook))->toBeTrue();

    runDelivery(pendingDeliveryFor($webhook), manual: true)->assertNotReleased();
    expect($webhook->fresh()->isEnabled())->toBeTrue();

    $works = pendingDeliveryFor($webhook);
    runDelivery($works, manual: true)->assertNotReleased();

    Http::assertSentCount(3);
    expect($works->fresh()->status)->toBe(WebhookDeliveryStatus::Delivered)
        ->and($webhook->fresh()->last_delivered_at)->not->toBeNull()
        ->and(webhookIsHeld($webhook))->toBeFalse();
});

test('a manual run with an unreadable secret ends failed without throwing', function (): void {
    Exceptions::fake();
    Http::fake();
    $webhook = Webhook::factory()->create();
    DB::table('webhooks')->where('id', $webhook->id)->update(['secret' => 'not-encrypted']);
    $delivery = pendingDeliveryFor($webhook);

    runDelivery($delivery, manual: true)->assertNotReleased()->assertNotFailed();

    Http::assertNothingSent();
    Exceptions::assertReported(DecryptException::class);
    expect($delivery->fresh()->status)->toBe(WebhookDeliveryStatus::Failed)
        ->and($delivery->fresh()->error)->toBe('The delivery could not be sent.');
});

test('our own fault is thrown and does not count against the receiver', function (): void {
    $webhook = Webhook::factory()->create();
    DB::table('webhooks')->where('id', $webhook->id)->update(['secret' => 'not-encrypted']);
    $delivery = pendingDeliveryFor($webhook);

    expect(fn () => runDelivery($delivery))->toThrow(DecryptException::class);

    expect(RateLimiter::attempts(WebhookHealth::holdKey($webhook->id)))->toBe(0)
        ->and($webhook->fresh()->first_failed_at)->toBeNull()
        ->and($delivery->fresh()->attempts)->toBe(0);
});

test('a job that failed for good marks only its own pending run', function (): void {
    $webhook = Webhook::factory()->create();
    $own = pendingDeliveryFor($webhook, ['next_attempt_at' => now()]);
    $resent = pendingDeliveryFor($webhook);
    $delivered = WebhookDelivery::factory()->delivered()->create(['webhook_id' => $webhook->id]);

    (new DeliverWebhook($own, $own->run_id))->failed(new RuntimeException('secret detail'));
    (new DeliverWebhook($resent, (string) Str::uuid()))->failed(new RuntimeException('x'));
    (new DeliverWebhook($delivered, $delivered->run_id))->failed(new RuntimeException('x'));

    expect($own->fresh()->status)->toBe(WebhookDeliveryStatus::Failed)
        ->and($own->fresh()->error)->toBe('The delivery could not be sent.')
        ->and($own->fresh()->next_attempt_at)->toBeNull()
        ->and($resent->fresh()->status)->toBe(WebhookDeliveryStatus::Pending)
        ->and($delivered->fresh()->status)->toBe(WebhookDeliveryStatus::Delivered);
});

test('a delivery resent while the old run was sending belongs to the new run', function (int $status): void {
    $webhook = Webhook::factory()->create();
    $delivery = pendingDeliveryFor($webhook);
    $newRun = (string) Str::uuid();
    Http::fake(function () use ($delivery, $newRun, $status) {
        WebhookDelivery::query()->whereKey($delivery->id)->update(['run_id' => $newRun]);

        return Http::response('', $status);
    });

    runDelivery($delivery)->assertNotReleased();

    expect($delivery->fresh()->status)->toBe(WebhookDeliveryStatus::Pending)
        ->and($delivery->fresh()->run_id)->toBe($newRun)
        ->and($delivery->fresh()->attempts)->toBe(0)
        ->and($webhook->fresh()->isEnabled())->toBeTrue()
        ->and($webhook->fresh()->first_failed_at)->toBeNull();
})->with([200, 410, 500]);

test('two workers failing the same attempt count it once and leave one retry', function (): void {
    $delivery = pendingDeliveryFor(Webhook::factory()->create());
    Http::fake(function () use ($delivery) {
        WebhookDelivery::query()->whereKey($delivery->id)->increment('attempts');

        return Http::response('', 500);
    });

    runDelivery($delivery)->assertDeleted()->assertNotReleased();

    expect($delivery->fresh()->attempts)->toBe(1)
        ->and($delivery->fresh()->status)->toBe(WebhookDeliveryStatus::Pending);
});

test("a deleted webhook's job does nothing", function (): void {
    Http::fake();
    $webhook = Webhook::factory()->create();
    $delivery = pendingDeliveryFor($webhook);
    $job = new DeliverWebhook($delivery, $delivery->run_id);

    $webhook->delete();
    runWebhookJob($job)->assertNotReleased()->assertNotFailed();

    Http::assertNothingSent();
    expect($job->deleteWhenMissingModels)->toBeTrue();
});

test('the queue gives a run seven days', function (): void {
    $delivery = pendingDeliveryFor(Webhook::factory()->create(), ['created_at' => now()->subDays(2)]);

    expect((new DeliverWebhook($delivery, $delivery->run_id))->retryUntil()->getTimestamp())->toBe(now()->addDays(5)->getTimestamp())
        ->and((new DeliverWebhook($delivery, $delivery->run_id, manual: true))->retryUntil()->getTimestamp())->toBe(now()->addDays(7)->getTimestamp());
});
