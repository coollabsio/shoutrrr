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
use App\Services\Webhooks\WebhookSigner;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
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

/**
 * Make the same WebhookManager call from two PHP processes at the same moment,
 * on one SQLite file. Each waits 200 ms after every read, so without a lock both
 * would decide on what they read before either wrote.
 *
 * @param  Closure(): list<string>  $arrange  fills the database and returns the `$args` for $call
 * @param  string  $call  PHP that sets the closure `$call` from `$manager` and `$args`
 * @param  Closure(list<string>): void  $assert  gets 'done' or the exception message of each, sorted
 */
function raceWebhookManagers(Closure $arrange, string $call, Closure $assert): void
{
    $database = (string) tempnam(sys_get_temp_dir(), 'webhook-race');
    $original = config('database.default');
    config(['database.connections.webhook_race' => [...config('database.connections.sqlite'), 'database' => $database]]);

    $script = <<<'PHP'
        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        $app->instance(App\Support\DnsResolver::class, new class extends App\Support\DnsResolver {
            public function lookup(string $host): array { return ['93.184.216.34']; }
        });
        $manager = $app->make(App\Services\Webhooks\WebhookManager::class);
        $startAt = (float) $argv[1];
        $args = array_slice($argv, 2);
        PHP."\n{$call}\n".<<<'PHP'
        Illuminate\Support\Facades\DB::listen(function ($query): void {
            if (str_starts_with($query->sql, 'select')) { usleep(200_000); }
        });
        while (microtime(true) < $startAt) { usleep(1000); }
        try {
            $call();
            echo 'done';
        } catch (Throwable $e) {
            echo $e->getMessage();
        }
        PHP;

    try {
        Artisan::call('migrate', ['--database' => 'webhook_race', '--force' => true]);
        DB::setDefaultConnection('webhook_race');

        $arguments = [(string) (microtime(true) + 2), ...$arrange()];
        $processes = array_map(function () use ($script, $arguments, $database): Process {
            $process = new Process([PHP_BINARY, '-r', $script, '--', ...$arguments], base_path(), [
                'APP_KEY' => config('app.key'),
                'DB_CONNECTION' => 'sqlite',
                'DB_DATABASE' => $database,
                'QUEUE_CONNECTION' => 'database',
            ], timeout: 25);
            $process->start();

            return $process;
        }, [1, 2]);

        $results = array_map(function (Process $process): string {
            $process->wait();

            return $process->getOutput().$process->getErrorOutput();
        }, $processes);
        sort($results);

        $assert($results);
    } finally {
        DB::setDefaultConnection($original);
        DB::purge('webhook_race');
        @unlink($database);
    }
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

/** Store a webhook's secrets as they are after the server's APP_KEY was replaced. */
function loseWebhookSecrets(Webhook $webhook): void
{
    $oldKey = new Encrypter(random_bytes(32), 'AES-256-CBC');

    DB::table('webhooks')->where('id', $webhook->id)->update([
        'secret' => $oldKey->encryptString(WebhookSigner::newSecret()),
        'previous_secret' => $oldKey->encryptString(WebhookSigner::newSecret()),
        'previous_secret_expires_at' => now()->addHour(),
    ]);
}

test('a secret that can no longer be read is replaced without keeping it', function (): void {
    $webhook = Webhook::factory()->create();
    loseWebhookSecrets($webhook);

    $secret = webhookManager()->rotateSecret($webhook->fresh());

    expect($webhook->fresh()->signingSecrets())->toBe([$secret])
        ->and($webhook->fresh()->previous_secret)->toBeNull()
        ->and($webhook->fresh()->previous_secret_expires_at)->toBeNull();

    $next = webhookManager()->rotateSecret($webhook->fresh());
    expect($webhook->fresh()->signingSecrets())->toBe([$next, $secret]);
});

test('a webhook whose secret can no longer be read can still be managed', function (): void {
    Queue::fake();
    [, $workspace, $token] = issuedKey();
    $webhook = Webhook::factory()->for($workspace)->create();
    loseWebhookSecrets($webhook);
    $path = "/api/v1/webhooks/{$webhook->id}";
    $this->withToken($token);

    $this->getJson('/api/v1/webhooks')->assertOk()->assertJsonPath('data.0.id', $webhook->id);
    $this->getJson($path)->assertOk();
    $this->patchJson($path, ['name' => 'Renamed', 'url' => 'https://new.example.com/in', 'events' => ['post.failed']])
        ->assertOk()
        ->assertJsonPath('webhook.name', 'Renamed')
        ->assertJsonPath('webhook.url', 'https://new.example.com/in')
        ->assertJsonPath('webhook.events', ['post.failed']);
    $this->patchJson($path, ['enabled' => false])->assertOk()->assertJsonPath('webhook.status', 'off');
    $this->patchJson($path, ['enabled' => true])->assertOk()->assertJsonPath('webhook.status', 'working');
    $secret = $this->postJson("{$path}/rotate-secret")->assertOk()->json('secret');
    expect($webhook->fresh()->signingSecrets())->toBe([$secret]);

    loseWebhookSecrets($webhook);
    $this->deleteJson($path)->assertOk();
    expect(Webhook::query()->count())->toBe(0);
});

test('every change locks with a write first, and the webhook before its deliveries', function (): void {
    Queue::fake();
    $delivery = WebhookDelivery::factory()->failed()->create();
    $webhook = Webhook::query()->findOrFail($delivery->webhook_id);
    $user = User::factory()->create();
    $statements = function (Closure $action): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $action();

        return array_map(
            fn (array $query): string => Str::match('/^insert into|^update|count|exists/', $query['query']).' '.Str::match('/(?:from|into|update) (\w+)/', unquotedSql($query['query'])),
            DB::getQueryLog(),
        );
    };

    // SQLite can't wait for a lock once a transaction has read, and MySQL deadlocks when two orders meet.
    expect($statements(fn () => webhookManager()->rotateSecret($webhook))[0])->toBe('update webhooks')
        ->and(array_slice($statements(fn () => webhookManager()->create($webhook->workspace_id, $user, ['name' => 'n8n', 'url' => 'https://hooks.example.com/in', 'events' => ['post.failed']])), 0, 4))
        ->toBe(['count webhooks', 'update workspaces', 'count webhooks', 'insert into webhooks'])
        ->and($statements(fn () => webhookManager()->resend($delivery)))
        ->toBe(['update webhooks', 'exists webhooks', 'update webhook_deliveries'])
        ->and($statements(fn () => webhookManager()->sendTest($webhook)))
        ->toBe(['update webhooks', 'exists webhooks', 'update webhook_deliveries', 'exists webhook_deliveries', 'insert into webhook_deliveries'])
        ->and(array_slice($statements(fn () => app(WebhookHealth::class)->disable($webhook, WebhookDisabledReason::Manual)), 0, 2))
        ->toBe(['update webhooks', 'update webhook_deliveries']);
});

test('a full workspace is refused before the URL is looked up', function (): void {
    $workspace = Workspace::factory()->create();
    Webhook::factory()->count(10)->for($workspace)->create();

    expect(fn () => webhookManager()->create($workspace->id, User::factory()->create(), ['name' => 'n8n', 'url' => 'https://nowhere.example.com/in', 'events' => ['post.failed']]))
        ->toThrow(ValidationException::class, 'A workspace can have up to 10 webhooks.');
});

test('two simultaneous creates cannot pass the limit', function (): void {
    $this->travelBack();

    raceWebhookManagers(
        arrange: function (): array {
            $workspace = Workspace::factory()->create();
            Webhook::factory()->count(9)->for($workspace)->create();

            return [$workspace->id, User::factory()->create()->id];
        },
        call: <<<'PHP'
            $user = App\Models\User::query()->findOrFail($args[1]);
            $call = fn () => $manager->create($args[0], $user, ['name' => 'n', 'url' => 'https://hooks.example.com/in', 'events' => ['post.failed']]);
            PHP,
        assert: function (array $results): void {
            expect($results)->toBe(['A workspace can have up to 10 webhooks.', 'done'])
                ->and(Webhook::query()->count())->toBe(10);
        },
    );
});

test('two simultaneous test sends queue one', function (): void {
    $this->travelBack();

    raceWebhookManagers(
        arrange: fn (): array => [Webhook::factory()->create()->id],
        call: <<<'PHP'
            $webhook = App\Models\Webhook::query()->findOrFail($args[0]);
            $call = fn () => $manager->sendTest($webhook);
            PHP,
        assert: function (array $results): void {
            expect($results)->toBe(['A test is already waiting to be sent.', 'done'])
                ->and(WebhookDelivery::query()->count())->toBe(1)
                ->and(DB::table('jobs')->count())->toBe(1);
        },
    );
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

test('a resend clears the previous result', function (): void {
    Queue::fake();
    $delivery = WebhookDelivery::factory()->delivered()->create(['response_excerpt' => 'thanks', 'error' => 'old', 'duration_ms' => 84]);

    $resent = webhookManager()->resend($delivery);

    foreach ([$resent, $delivery->fresh()] as $row) {
        expect($row->only(['status', 'attempts', 'delivered_at', 'response_code', 'response_excerpt', 'error', 'duration_ms']))->toBe([
            'status' => WebhookDeliveryStatus::Pending,
            'attempts' => 1,
            'delivered_at' => null,
            'response_code' => null,
            'response_excerpt' => null,
            'error' => null,
            'duration_ms' => null,
        ]);
    }
});

test('a resend that cannot be queued is not left waiting', function (): void {
    Exceptions::fake();
    $delivery = WebhookDelivery::factory()->delivered()->create();
    Bus::partialMock()->shouldReceive('dispatch')->andThrow(new RuntimeException('queue is down'));

    $resent = webhookManager()->resend($delivery);

    foreach ([$resent, $delivery->fresh()] as $row) {
        expect($row->status)->toBe(WebhookDeliveryStatus::Failed)
            ->and($row->error)->toBe('Could not be queued.')
            ->and($row->delivered_at)->toBeNull()
            ->and($row->response_code)->toBeNull();
    }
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

test('a second test is refused only while the first is waiting', function (): void {
    Queue::fake();
    $webhook = Webhook::factory()->create();
    WebhookDelivery::factory()->create(['webhook_id' => $webhook->id]);
    WebhookDelivery::factory()->create(['event' => WebhookEvent::Test]);

    $first = webhookManager()->sendTest($webhook);

    expect(fn () => webhookManager()->sendTest($webhook))
        ->toThrow(WebhookActionRefused::class, 'A test is already waiting to be sent.');
    Queue::assertPushed(DeliverWebhook::class, 1);

    $first->update(['status' => WebhookDeliveryStatus::Failed]);
    webhookManager()->sendTest($webhook);
    Queue::assertPushed(DeliverWebhook::class, 2);
});

test('a test the queue lost long ago no longer blocks a new one', function (): void {
    Queue::fake();
    $webhook = Webhook::factory()->create();
    $lost = webhookManager()->sendTest($webhook);

    $this->travel(16)->minutes();
    $next = webhookManager()->sendTest($webhook);

    expect($lost->fresh()->status)->toBe(WebhookDeliveryStatus::Failed)
        ->and($lost->fresh()->error)->toBe(WebhookDelivery::ERROR_LOST)
        ->and($next->status)->toBe(WebhookDeliveryStatus::Pending);
    Queue::assertPushed(DeliverWebhook::class, 2);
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
