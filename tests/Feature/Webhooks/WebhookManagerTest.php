<?php

declare(strict_types=1);

use App\Enums\WebhookDeliveryStatus;
use App\Enums\WebhookDisabledReason;
use App\Enums\WebhookEvent;
use App\Exceptions\WebhookActionRefused;
use App\Jobs\DeliverWebhook;
use App\Models\User;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Models\Workspace;
use App\Services\Webhooks\WebhookHealth;
use App\Services\Webhooks\WebhookManager;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;

beforeEach(function (): void {
    fakeDns(['hooks.example.com' => ['93.184.216.34'], 'new.example.com' => ['93.184.216.35']]);
    Notification::fake();
    $this->freezeSecond();
});

function webhookManager(): WebhookManager
{
    return app(WebhookManager::class);
}

function tripWebhookHold(Webhook $webhook): void
{
    RateLimiter::increment(WebhookHealth::holdKey($webhook->id), WebhookHealth::HOLD_SECONDS, WebhookHealth::HOLD_FAILURES);
}

test('turning off fails what was waiting, turning on starts clean', function (): void {
    $webhook = Webhook::factory()->failingSince(now()->subDays(6))->create();
    $waiting = WebhookDelivery::factory()->create(['webhook_id' => $webhook->id, 'next_attempt_at' => now()->addHour()]);
    $sent = WebhookDelivery::factory()->delivered()->create(['webhook_id' => $webhook->id]);

    $off = webhookManager()->update($webhook, ['enabled' => false]);

    expect($off->isEnabled())->toBeFalse()
        ->and($off->disabled_reason)->toBe(WebhookDisabledReason::Manual)
        ->and($waiting->fresh()->status)->toBe(WebhookDeliveryStatus::Failed)
        ->and($waiting->fresh()->error)->toBe('The webhook was turned off.')
        ->and($waiting->fresh()->next_attempt_at)->toBeNull()
        ->and($sent->fresh()->status)->toBe(WebhookDeliveryStatus::Delivered);

    tripWebhookHold($webhook);
    $on = webhookManager()->update($off, ['enabled' => true]);

    expect($on->isEnabled())->toBeTrue()
        ->and($on->disabled_reason)->toBeNull()
        ->and($on->first_failed_at)->toBeNull()
        ->and(RateLimiter::attempts(WebhookHealth::holdKey($webhook->id)))->toBe(0)
        ->and($waiting->fresh()->status)->toBe(WebhookDeliveryStatus::Failed);
});

test('saving a webhook that is already on keeps its failing streak and hold', function (): void {
    $since = now()->subDay();
    $webhook = Webhook::factory()->failingSince($since)->create();
    tripWebhookHold($webhook);

    $saved = webhookManager()->update($webhook, ['name' => 'Renamed', 'url' => $webhook->url, 'enabled' => true]);

    expect($saved->name)->toBe('Renamed')
        ->and($saved->first_failed_at?->equalTo($since))->toBeTrue()
        ->and(RateLimiter::attempts(WebhookHealth::holdKey($webhook->id)))->toBe(3);
});

test('an edit made from a stale copy does not undo a switch-off', function (): void {
    $webhook = Webhook::factory()->create();
    [$renaming, $turningOn] = [$webhook->fresh(), $webhook->fresh()];
    app(WebhookHealth::class)->disable($webhook, WebhookDisabledReason::Gone);

    $renamed = webhookManager()->update($renaming, ['name' => 'Renamed']);

    expect($renamed->isEnabled())->toBeFalse()
        ->and($renamed->disabled_reason)->toBe(WebhookDisabledReason::Gone)
        ->and(webhookManager()->update($turningOn, ['enabled' => true])->isEnabled())->toBeTrue();
});

test('changing the URL clears the failing streak and the hold', function (): void {
    Http::fake();
    $webhook = Webhook::factory()->failingSince(now()->subDay())->create();
    $delivery = WebhookDelivery::factory()->create(['webhook_id' => $webhook->id, 'attempts' => 2]);
    $job = new DeliverWebhook($delivery->fresh(), $delivery->run_id);
    tripWebhookHold($webhook);

    $moved = webhookManager()->update($webhook, ['url' => 'https://new.example.com/in']);

    expect($moved->url)->toBe('https://new.example.com/in')
        ->and($moved->first_failed_at)->toBeNull()
        ->and(RateLimiter::attempts(WebhookHealth::holdKey($webhook->id)))->toBe(0);

    runWebhookJob($job);

    Http::assertSentCount(1);
    Http::assertSent(fn ($request): bool => $request->url() === 'https://new.example.com/in');
    expect($delivery->fresh()->status)->toBe(WebhookDeliveryStatus::Delivered);
});

test('an answer from the old URL says nothing about a new one', function (int $status): void {
    $webhook = Webhook::factory()->failingSince(now()->subDays(6))->create();
    $delivery = WebhookDelivery::factory()->create(['webhook_id' => $webhook->id]);
    Http::fake(function () use ($webhook, $status) {
        webhookManager()->update($webhook, ['url' => 'https://new.example.com/in']);

        return Http::response('', $status);
    });

    runWebhookJob(new DeliverWebhook($delivery->fresh(), $delivery->run_id));

    expect($webhook->fresh()->isEnabled())->toBeTrue()
        ->and($webhook->fresh()->first_failed_at)->toBeNull();
    Notification::assertNothingSent();
})->with(['gone' => [410], 'failing' => [500]]);

test('a refused URL changes nothing', function (): void {
    $webhook = Webhook::factory()->create(['name' => 'Before']);

    expect(fn () => webhookManager()->update($webhook, ['name' => 'After', 'url' => 'http://new.example.com/in', 'enabled' => false]))
        ->toThrow(ValidationException::class, 'Webhook URLs must use https.');

    expect($webhook->fresh()->name)->toBe('Before')
        ->and($webhook->fresh()->isEnabled())->toBeTrue();
});

test('an unchanged URL is not looked up again', function (): void {
    $webhook = Webhook::factory()->create(['url' => 'https://down.example.com/in']);

    expect(webhookManager()->update($webhook, ['name' => 'Renamed', 'url' => 'https://down.example.com/in'])->name)->toBe('Renamed');
});

test('rotating keeps the old secret for 24 hours, and rotating again drops the oldest', function (): void {
    $webhook = Webhook::factory()->create();
    $first = $webhook->secret;
    // A second person's copy of the same webhook, loaded before the first rotation.
    $stale = $webhook->fresh();

    $second = webhookManager()->rotateSecret($webhook);
    expect($second)->toMatch('#^whsec_[A-Za-z0-9+/]{43}=$#')
        ->not->toBe($first)
        ->and($webhook->fresh()->signingSecrets())->toBe([$second, $first]);

    $third = webhookManager()->rotateSecret($stale);
    expect($webhook->fresh()->signingSecrets())->toBe([$third, $second]);

    $this->travel(24)->hours();
    expect($webhook->fresh()->signingSecrets())->toBe([$third]);
});

test('rotating and creating start with a write, so they cannot deadlock on SQLite', function (): void {
    $webhook = Webhook::factory()->create();
    $user = User::factory()->create();
    DB::enableQueryLog();

    webhookManager()->rotateSecret($webhook);
    expect(DB::getQueryLog()[0]['query'])->toStartWith('update "webhooks"');

    DB::flushQueryLog();
    webhookManager()->create($webhook->workspace_id, $user, ['name' => 'n8n', 'url' => 'https://hooks.example.com/in', 'events' => ['post.failed']]);
    expect(DB::getQueryLog()[0]['query'])->toStartWith('update "workspaces"');
});

test('two simultaneous creates cannot pass the limit', function (): void {
    $this->travelBack();
    $database = (string) tempnam(sys_get_temp_dir(), 'webhook-limit');
    $original = config('database.default');
    config(['database.connections.webhook_limit' => [...config('database.connections.sqlite'), 'database' => $database]]);

    // Waits 300 ms between counting and inserting, so without a lock both would count 9.
    $script = <<<'PHP'
        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        $app->instance(App\Support\DnsResolver::class, new class extends App\Support\DnsResolver {
            public function lookup(string $host): array { return ['93.184.216.34']; }
        });
        $user = App\Models\User::query()->findOrFail($argv[2]);
        Illuminate\Support\Facades\DB::listen(function ($query): void {
            if (str_contains($query->sql, 'count(*)')) { usleep(300_000); }
        });
        $manager = $app->make(App\Services\Webhooks\WebhookManager::class);
        while (microtime(true) < (float) $argv[3]) { usleep(1000); }
        try {
            $manager->create($argv[1], $user, ['name' => 'n', 'url' => 'https://hooks.example.com/in', 'events' => ['post.failed']]);
            echo 'created';
        } catch (Throwable $e) {
            echo $e->getMessage();
        }
        PHP;

    try {
        Artisan::call('migrate', ['--database' => 'webhook_limit', '--force' => true]);
        DB::setDefaultConnection('webhook_limit');

        $workspace = Workspace::factory()->create();
        $user = User::factory()->create();
        Webhook::factory()->count(9)->for($workspace)->create();

        $startAt = (string) (microtime(true) + 2);
        $processes = array_map(function () use ($script, $workspace, $user, $startAt, $database): Process {
            $process = new Process([PHP_BINARY, '-r', $script, '--', $workspace->id, $user->id, $startAt], base_path(), [
                'APP_KEY' => config('app.key'),
                'DB_CONNECTION' => 'sqlite',
                'DB_DATABASE' => $database,
            ], timeout: 25);
            $process->start();

            return $process;
        }, [1, 2]);

        $results = array_map(function (Process $process): string {
            $process->wait();

            return $process->getOutput().$process->getErrorOutput();
        }, $processes);
        sort($results);

        expect($results)->toBe(['A workspace can have up to 10 webhooks.', 'created'])
            ->and(Webhook::query()->count())->toBe(10);
    } finally {
        DB::setDefaultConnection($original);
        DB::purge('webhook_limit');
        @unlink($database);
    }
});

test('resending twice queues one send', function (): void {
    Queue::fake();
    Http::fake();
    $delivery = WebhookDelivery::factory()->failed()->create();
    $oldJob = new DeliverWebhook($delivery->fresh(), $delivery->run_id);
    $sameDelivery = $delivery->fresh();

    $resent = webhookManager()->resend($delivery);

    expect($resent->status)->toBe(WebhookDeliveryStatus::Pending)
        ->and($resent->next_attempt_at)->toBeNull()
        ->and($resent->attempts)->toBe(8)
        ->and(fn () => webhookManager()->resend($sameDelivery))
        ->toThrow(WebhookActionRefused::class, 'This delivery is already waiting to be sent.');
    Queue::assertPushed(DeliverWebhook::class, 1);
    Queue::assertPushed(fn (DeliverWebhook $job): bool => $job->manual && $job->runId === $delivery->fresh()->run_id);

    runWebhookJob($oldJob);
    Http::assertNothingSent();

    runWebhookJob(Queue::pushed(DeliverWebhook::class)->sole());
    Http::assertSentCount(1);
    expect($delivery->fresh()->status)->toBe(WebhookDeliveryStatus::Delivered)
        ->and($delivery->fresh()->attempts)->toBe(9);
});

test('a resend keeps the same webhook-id and body', function (): void {
    Http::fake();
    $delivery = WebhookDelivery::factory()->delivered()->create(['body' => '{"type":"post.published","data":{"text":"é /"}}']);

    webhookManager()->resend($delivery);

    Http::assertSentCount(1);
    Http::assertSent(fn ($request): bool => $request->header('webhook-id') === [$delivery->id]
        && $request->body() === '{"type":"post.published","data":{"text":"é /"}}');
});

test('a resend that cannot be queued is not left waiting', function (): void {
    Exceptions::fake();
    $delivery = WebhookDelivery::factory()->failed()->create();
    Bus::partialMock()->shouldReceive('dispatch')->andThrow(new RuntimeException('queue is down'));

    $resent = webhookManager()->resend($delivery);

    expect($resent->status)->toBe(WebhookDeliveryStatus::Failed)
        ->and($resent->error)->toBe('Could not be queued.')
        ->and($delivery->fresh()->status)->toBe(WebhookDeliveryStatus::Failed);
    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'queue is down');
});

test('a resend is refused while the webhook is off, even from a stale copy', function (): void {
    Queue::fake();
    $delivery = WebhookDelivery::factory()->failed()->create();
    $delivery->load('webhook');
    Webhook::query()->whereKey($delivery->webhook_id)->update(['disabled_at' => now()]);

    expect(fn () => webhookManager()->resend($delivery))
        ->toThrow(WebhookActionRefused::class, 'This webhook is turned off. Turn it on first.')
        ->and($delivery->fresh()->status)->toBe(WebhookDeliveryStatus::Failed);
    Queue::assertNothingPushed();
});

test('a test send works on any subscription and is refused while off', function (): void {
    Http::fake();
    $webhook = Webhook::factory()->create(['events' => ['post.failed']]);
    tripWebhookHold($webhook);

    $delivery = webhookManager()->sendTest($webhook);

    Http::assertSentCount(1);
    expect($delivery->event)->toBe(WebhookEvent::Test)
        ->and(webhookBody($delivery)['type'])->toBe('webhook.test')
        ->and(webhookBody($delivery)['data'])->toBe(['message' => 'This is a test from Shoutrrr.'])
        ->and($delivery->fresh()->status)->toBe(WebhookDeliveryStatus::Delivered);

    $stale = $webhook->fresh();
    webhookManager()->update($webhook, ['enabled' => false]);

    expect(fn () => webhookManager()->sendTest($stale))
        ->toThrow(WebhookActionRefused::class, 'This webhook is turned off. Turn it on first.');
    Http::assertSentCount(1);
    expect(WebhookDelivery::query()->count())->toBe(1);
});

test('lookups find nothing without a workspace in Context', function (): void {
    $delivery = WebhookDelivery::factory()->create();
    $webhook = Webhook::query()->findOrFail($delivery->webhook_id);

    expect(webhookManager()->find($webhook->id))->toBeNull()
        ->and(webhookManager()->findDelivery($webhook, $delivery->id))->toBeNull()
        ->and(webhookManager()->list())->toBeEmpty();

    Context::add('workspace_id', $webhook->workspace_id);

    expect(webhookManager()->find($webhook->id)?->id)->toBe($webhook->id)
        ->and(webhookManager()->findDelivery($webhook, $delivery->id)?->id)->toBe($delivery->id)
        ->and(webhookManager()->list())->toHaveCount(1);
});
