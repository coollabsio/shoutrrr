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
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;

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
