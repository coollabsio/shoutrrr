<?php

declare(strict_types=1);

use App\Dto\Publishing\PublishResult;
use App\Enums\PostTargetStatus;
use App\Enums\WebhookDeliveryStatus;
use App\Jobs\DeliverWebhook;
use App\Jobs\Middleware\LimitsWebhookTime;
use App\Jobs\PublishPostTarget;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Services\Webhooks\WebhookHealth;
use Illuminate\Cache\RateLimiter as CacheRateLimiter;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Process;

beforeEach(function (): void {
    config(['queue.default' => 'database']);
    fakeDns(['hooks.example.com' => ['93.184.216.34']]);
    $this->freezeSecond();
});

function queueDeliveryFor(Webhook $webhook): WebhookDelivery
{
    $delivery = WebhookDelivery::factory()->create(['webhook_id' => $webhook->id]);
    DeliverWebhook::dispatch($delivery, $delivery->run_id);

    return $delivery;
}

/** One job on the same plain command the default install runs. */
function workOneJob(): void
{
    Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--tries' => 3, '--sleep' => 0]);
}

function travelToNextJob(): void
{
    test()->travelTo(Date::createFromTimestamp((int) DB::table('jobs')->min('available_at')));
}

test('a plain worker retries past its own --tries limit', function (): void {
    Http::fake(['*' => Http::response('', 500)]);
    $delivery = queueDeliveryFor(Webhook::factory()->create());

    foreach (range(1, 5) as $ignored) {
        travelToNextJob();
        workOneJob();
    }

    Http::assertSentCount(5);
    expect($delivery->fresh()->attempts)->toBe(5)
        ->and($delivery->fresh()->status)->toBe(WebhookDeliveryStatus::Pending)
        ->and(DB::table('jobs')->count())->toBe(1)
        ->and(DB::table('failed_jobs')->count())->toBe(0);
});

test('a given-up delivery leaves no failed job', function (): void {
    Http::fake(['*' => Http::response('', 500)]);
    $delivery = queueDeliveryFor(Webhook::factory()->create());

    foreach (range(1, 8) as $ignored) {
        travelToNextJob();
        workOneJob();
    }

    expect($delivery->fresh()->attempts)->toBe(8)
        ->and($delivery->fresh()->status)->toBe(WebhookDeliveryStatus::Failed)
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0);
});

test('our own fault ends the delivery after three tries instead of leaving it pending', function (): void {
    Http::fake();
    $delivery = queueDeliveryFor(Webhook::factory()->create(['secret' => 'malformed']));

    foreach (range(1, 2) as $ignored) {
        workOneJob();
        expect($delivery->fresh()->status)->toBe(WebhookDeliveryStatus::Pending);
        $this->travel(300)->seconds();
    }
    workOneJob();

    Http::assertNothingSent();
    expect($delivery->fresh()->status)->toBe(WebhookDeliveryStatus::Failed)
        ->and($delivery->fresh()->error)->toBe('The delivery could not be sent.')
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(1);
});

test('a worker that was down for over seven days marks the delivery failed', function (): void {
    Http::fake();
    $delivery = queueDeliveryFor(Webhook::factory()->create());

    $this->travel(8)->days();
    workOneJob();

    Http::assertNothingSent();
    expect($delivery->fresh()->status)->toBe(WebhookDeliveryStatus::Failed)
        ->and($delivery->fresh()->error)->toBe('The delivery could not be sent.')
        ->and(DB::table('jobs')->count())->toBe(0);
});

test("a deleted webhook's queued job disappears", function (): void {
    Http::fake();
    $webhook = Webhook::factory()->create();
    queueDeliveryFor($webhook);
    $webhook->delete();

    workOneJob();

    Http::assertNothingSent();
    expect(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0);
});

test('a slow receiver leaves room for publishing', function (): void {
    $webhook = Webhook::factory()->create();
    $sends = 0;
    Http::fake(function () use ($webhook, &$sends) {
        $sends++;
        // Each send costs a third of the webhook's 10 seconds a minute.
        RateLimiter::increment(LimitsWebhookTime::webhookKey($webhook->id), 60, 3_400);

        return Http::response('', 200);
    });

    foreach (range(1, 30) as $ignored) {
        queueDeliveryFor($webhook);
    }

    $sendsBeforePublish = null;
    bindConnector(function () use (&$sends, &$sendsBeforePublish): PublishResult {
        $sendsBeforePublish = $sends;

        return PublishResult::success(['remote-1']);
    });
    $target = publishTarget();
    PublishPostTarget::dispatch($target);

    foreach (range(1, 31) as $ignored) {
        workOneJob();
    }

    expect($sendsBeforePublish)->toBe(3)
        ->and($target->fresh()->status)->toBe(PostTargetStatus::Published)
        ->and(WebhookDelivery::query()->where('status', WebhookDeliveryStatus::Pending)->where('attempts', 0)->count())->toBe(27);
});

/**
 * One job on a real worker in its own process, whose DNS lookups never end.
 * Returns the signal that killed the worker, or null when it stopped by itself.
 */
function workOneJobInChildProcess(string $database): ?int
{
    $script = <<<'PHP'
        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';
        $kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
        $kernel->bootstrap();
        // The queued job names the connection its row lives on, so the child needs the same one.
        config([
            'database.connections.webhook_timeout' => config('database.connections.sqlite'),
            'database.default' => 'webhook_timeout',
        ]);
        $app->instance(App\Support\DnsResolver::class, new class extends App\Support\DnsResolver {
            public function lookup(string $host): array
            {
                sleep(30);
                return [];
            }
        });
        $kernel->call('queue:work', ['connection' => 'database', '--tries' => 3, '--max-jobs' => 1, '--stop-when-empty' => true, '--sleep' => 0]);
        PHP;

    $process = new Process([PHP_BINARY, '-r', $script], base_path(), [
        'APP_KEY' => config('app.key'),
        'DB_CONNECTION' => 'sqlite',
        'DB_DATABASE' => $database,
        'CACHE_STORE' => 'database',
        'CACHE_PREFIX' => 'webhook-timeout-test',
        'QUEUE_CONNECTION' => 'database',
    ], timeout: 25);

    try {
        $process->mustRun();
    } catch (ProcessSignaledException $e) {
        return $e->getSignal();
    }

    return null;
}

test('a worker killed by a receiver that never answers still charges, holds and retries', function (): void {
    $this->travelBack();
    $database = (string) tempnam(sys_get_temp_dir(), 'webhook-timeout');
    $original = config('database.default');
    config([
        'database.connections.webhook_timeout' => [...config('database.connections.sqlite'), 'database' => $database],
        'cache.stores.webhook_timeout' => ['driver' => 'database', 'connection' => 'webhook_timeout', 'table' => 'cache', 'prefix' => 'webhook-timeout-test'],
    ]);

    try {
        Artisan::call('migrate', ['--database' => 'webhook_timeout', '--force' => true]);
        DB::setDefaultConnection('webhook_timeout');

        $webhook = Webhook::factory()->create();
        $delivery = queueDeliveryFor($webhook);
        $limits = new CacheRateLimiter(Cache::store('webhook_timeout'));
        // Every queued webhook job is due now and times out after 1 second instead of 20.
        $makeDue = fn (): int => DB::table('jobs')->update([
            'available_at' => 0,
            'payload' => DB::raw("json_set(payload, '$.timeout', 1)"),
        ]);

        // Three times: the worker's own limit of three exceptions must not end the delivery.
        foreach (range(1, 3) as $attempt) {
            $makeDue();
            expect(workOneJobInChildProcess($database))->toBe(SIGKILL)
                ->and($delivery->fresh()->attempts)->toBe($attempt)
                ->and($delivery->fresh()->status)->toBe(WebhookDeliveryStatus::Pending)
                ->and($delivery->fresh()->error)->toBe('The receiver took too long.')
                ->and($limits->attempts(WebhookHealth::holdKey($webhook->id)))->toBe($attempt)
                ->and($limits->attempts(LimitsWebhookTime::webhookKey($webhook->id)))->toBeGreaterThanOrEqual($attempt * 900)
                ->and($limits->attempts(LimitsWebhookTime::INSTANCE_KEY))->toBeGreaterThanOrEqual($attempt * 900)
                ->and(DB::table('jobs')->whereNull('reserved_at')->count())->toBe(1)
                ->and(DB::table('jobs')->count())->toBe(1)
                ->and(DB::table('failed_jobs')->count())->toBe(0);
        }

        // The job is queued a moment after the row is saved, on the real clock.
        $nextAttemptAt = (int) $delivery->fresh()->next_attempt_at?->getTimestamp();
        expect((int) DB::table('jobs')->value('available_at'))->toBeBetween($nextAttemptAt, $nextAttemptAt + 5);

        // The hold is on now: the next worker puts the job back without a lookup and lives.
        $makeDue();
        expect(workOneJobInChildProcess($database))->toBeNull()
            ->and($delivery->fresh()->attempts)->toBe(3)
            ->and(DB::table('jobs')->count())->toBe(1);
    } finally {
        DB::setDefaultConnection($original);
        DB::purge('webhook_timeout');
        @unlink($database);
    }
});
