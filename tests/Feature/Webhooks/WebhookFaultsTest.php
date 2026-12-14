<?php

declare(strict_types=1);

use App\Enums\WebhookEvent;
use App\Jobs\DeliverWebhook;
use App\Models\IdempotencyKey;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Services\Webhooks\WebhookDispatcher;
use App\Services\Webhooks\WebhookHealth;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\ConcurrencyErrorDetector;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Sentry\ClientBuilder;
use Sentry\Event;
use Sentry\Laravel\Http\SetRequestMiddleware;
use Sentry\Options;
use Sentry\SentrySdk;
use Sentry\Serializer\PayloadSerializer;
use Sentry\State\HubInterface;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;

/*
 * Laravel puts a failed query's values into its exception, and some databases
 * quote the row in their own message. Here those values are a webhook's URL, its
 * secret, and the text of someone's direct message.
 */

const FAULT_URL = 'https://hooks.example.com/in?key=url-secret';
const FAULT_NEW_URL = 'https://new.example.com/in?key=url-secret';
// Not valid base64. A trace shows the first 15 characters of an argument.
const FAULT_SECRET = 'whsec_not base64';
const FAULT_TEXT = 'words from a private message';

beforeEach(function (): void {
    fakeDns(['hooks.example.com' => ['93.184.216.34'], 'new.example.com' => ['93.184.216.35']]);
    config(['app.debug' => false]);
});

/**
 * Make the database refuse every insert or update of a table from now on, with a
 * message that quotes the row, as Postgres does for a broken constraint.
 */
function refuseWebhookWrites(string $table, string $operation, string $quoted): void
{
    if (DB::getDriverName() === 'pgsql') {
        DB::unprepared("alter table {$table} add constraint forced_fault check (false) not valid");

        return;
    }

    DB::unprepared("create trigger forced_fault before {$operation} on {$table} begin select raise(abort, 'Failing row contains ({$quoted}).'); end");
}

/** Everything a log, Sentry or the failed_jobs table could take from an exception. */
function renderWebhookFault(Throwable $fault): string
{
    $text = (string) $fault;

    for ($e = $fault; $e !== null; $e = $e->getPrevious()) {
        $text .= "\n".$e->getMessage().json_encode([
            $e instanceof PDOException ? $e->errorInfo : null,
            $e instanceof QueryException ? [$e->getSql(), $e->getRawSql(), $e->getBindings()] : null,
        ], JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    return $text;
}

function expectWebhookFaultHidesValues(string $text, string $webhookId): void
{
    expect($text)
        ->toContain($webhookId)
        ->toMatch('/SQLSTATE\[(23000|23514)]/')
        ->not->toContain('url-secret')
        ->not->toContain('whsec_')
        // How every encrypted value starts.
        ->not->toContain('eyJpdiI6')
        ->not->toContain(FAULT_TEXT);
}

test('a fault while recording a failing receiver hides the URL', function (int $status): void {
    Exceptions::fake();
    Http::fake(['*' => Http::response(FAULT_TEXT, $status)]);
    $webhook = Webhook::factory()->create(['url' => FAULT_URL]);
    $delivery = WebhookDelivery::factory()->create(['webhook_id' => $webhook->id]);
    refuseWebhookWrites('webhooks', 'update', FAULT_URL);

    $job = runWebhookJob(new DeliverWebhook($delivery->fresh(), $delivery->run_id));

    $status === 410 ? $job->assertDeleted() : $job->assertReleased();
    Exceptions::assertReportedCount(1);
    expectWebhookFaultHidesValues(renderWebhookFault(Exceptions::reported()[0]), $webhook->id);
})->with([500, 410]);

test('a fault while creating a webhook is a plain server error and hides its values', function (Closure $create): void {
    Exceptions::fake();
    refuseWebhookWrites('webhooks', 'insert', FAULT_URL);

    $create($this)->assertStatus(500);

    Exceptions::assertReportedCount(1);
    $fault = Exceptions::reported()[0];
    expect($fault)->toBeInstanceOf(QueryException::class);
    expectWebhookFaultHidesValues(renderWebhookFault($fault), '"webhooks"');
})->with([
    'REST' => function ($test): TestResponse {
        [, , $token] = issuedKey();

        return $test->withToken($token)
            ->postJson('/api/v1/webhooks', ['name' => 'n8n', 'url' => FAULT_URL, 'events' => ['post.failed']])
            ->assertExactJson(['message' => 'Server Error']);
    },
    'the settings page' => function ($test): TestResponse {
        ownerActingIn();

        return $test->post('/settings/workspace/webhooks', ['name' => 'n8n', 'url' => FAULT_URL, 'events' => ['post.failed']]);
    },
]);

test('a fault while changing the URL is a plain server error and hides both URLs', function (): void {
    Exceptions::fake();
    [, $workspace, $token] = issuedKey();
    $webhook = Webhook::factory()->for($workspace)->create(['url' => FAULT_URL]);
    refuseWebhookWrites('webhooks', 'update', FAULT_NEW_URL);

    $this->withToken($token)->patchJson("/api/v1/webhooks/{$webhook->id}", ['url' => FAULT_NEW_URL])
        ->assertStatus(500)
        ->assertExactJson(['message' => 'Server Error']);

    Exceptions::assertReportedCount(1);
    expectWebhookFaultHidesValues(renderWebhookFault(Exceptions::reported()[0]), $webhook->id);
});

test('a fault while keeping the answer for an Idempotency-Key hides the URL in it', function (): void {
    Exceptions::fake();
    [, $workspace, $token] = issuedKey();
    $webhook = Webhook::factory()->for($workspace)->create();
    IdempotencyKey::updating(fn () => refuseWebhookWrites('api_idempotency_keys', 'update', FAULT_NEW_URL));

    try {
        $this->withToken($token)
            ->patchJson("/api/v1/webhooks/{$webhook->id}", ['url' => FAULT_NEW_URL], ['Idempotency-Key' => 'k1'])
            ->assertStatus(500);
    } finally {
        IdempotencyKey::flushEventListeners();
    }

    Exceptions::assertReportedCount(1);
    expectWebhookFaultHidesValues(renderWebhookFault(Exceptions::reported()[0]), 'api_idempotency_keys');
})->skip(fn (): bool => DB::getDriverName() === 'pgsql', 'A check constraint would refuse the key itself.');

test('a fault while storing a delivery is swallowed and hides its body', function (): void {
    Exceptions::fake();
    $webhook = Webhook::factory()->create(['url' => FAULT_URL, 'events' => ['message.received']]);
    refuseWebhookWrites('webhook_deliveries', 'insert', FAULT_TEXT);

    app(WebhookDispatcher::class)->dispatch(WebhookEvent::MessageReceived, $webhook->workspace_id, fn (): array => ['text' => FAULT_TEXT]);

    Exceptions::assertReportedCount(1);
    expectWebhookFaultHidesValues(renderWebhookFault(Exceptions::reported()[0]), $webhook->id);
});

test('a failed job keeps no values either', function (): void {
    config(['queue.default' => 'database']);
    Http::fake(['*' => Http::response(FAULT_TEXT, 500)]);
    $webhook = Webhook::factory()->create(['url' => FAULT_URL]);
    $delivery = WebhookDelivery::factory()->create(['webhook_id' => $webhook->id, 'body' => json_encode(['text' => FAULT_TEXT])]);
    DeliverWebhook::dispatch($delivery, $delivery->run_id);
    refuseWebhookWrites('webhook_deliveries', 'update', FAULT_TEXT);

    foreach (range(1, 3) as $ignored) {
        Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--tries' => 3, '--sleep' => 0]);
        $this->travel(300)->seconds();
    }

    $failed = DB::table('failed_jobs')->sole();
    expectWebhookFaultHidesValues($failed->exception.$failed->payload, $webhook->id);
})->skip(fn (): bool => DB::getDriverName() === 'pgsql', 'The worker shares the transaction of the test, which the fault ends.');

test('a fault keeps the type and the words other code recognises it by', function (): void {
    $key = ['scope' => 's', 'key' => 'url-secret', 'method' => 'POST', 'path' => 'p', 'request_hash' => 'h', 'state' => 'completed', 'expires_at' => now()];
    $again = fn () => DB::transaction(fn () => IdempotencyKey::query()->create($key));
    $again();

    $duplicate = rescue($again, fn (Throwable $e): Throwable => $e, report: false);

    expect($duplicate)->toBeInstanceOf(UniqueConstraintViolationException::class)
        ->and($duplicate->columns)->toBe(['scope', 'key'])
        ->and(renderWebhookFault($duplicate))->not->toContain('url-secret');
});

test('a locked database is still recognised, without the rest of its message', function (): void {
    $webhook = Webhook::factory()->create();
    refuseWebhookWrites('webhooks', 'update', "database is locked\nDETAIL: ".FAULT_URL);

    $fault = rescue(fn () => DB::transaction(fn () => app(WebhookHealth::class)->succeeded($webhook)), fn (Throwable $e): Throwable => $e, report: false);

    expect((new ConcurrencyErrorDetector)->causedByConcurrencyError($fault))->toBeTrue()
        ->and(renderWebhookFault($fault))->toContain($webhook->id)->not->toContain('url-secret');
})->skip(fn (): bool => DB::getDriverName() === 'pgsql', 'Postgres has its own words for the same faults.');

/**
 * Send what is reported from now on to a list instead of Sentry, through the
 * app's own Sentry settings.
 *
 * @return ArrayObject<int, string> each event as it would leave this server
 */
function collectSentryEvents(): ArrayObject
{
    /** @var ArrayObject<int, string> $events */
    $events = new ArrayObject;
    config(['sentry.dsn' => 'https://public@o1.ingest.sentry.io/1', 'sentry.traces_sample_rate' => null]);

    app()->extend(ClientBuilder::class, fn (ClientBuilder $builder): ClientBuilder => $builder->setTransport(new class($events, $builder->getOptions()) implements TransportInterface
    {
        /** @param ArrayObject<int, string> $events */
        public function __construct(private readonly ArrayObject $events, private readonly Options $options) {}

        public function send(Event $event): Result
        {
            $this->events->append((new PayloadSerializer($this->options))->serialize($event));

            return new Result(ResultStatus::success(), $event);
        }

        public function close(?int $timeout = null): Result
        {
            return new Result(ResultStatus::success());
        }
    }));
    // Pushed at boot only when Sentry is set up.
    app(Kernel::class)->pushMiddleware(SetRequestMiddleware::class);
    app()->forgetInstance(HubInterface::class);
    SentrySdk::setCurrentHub(app(HubInterface::class));

    return $events;
}

test('Sentry gets a fault without the request that led to it', function (): void {
    [, $workspace, $token] = issuedKey();
    $webhook = Webhook::factory()->for($workspace)->create(['url' => FAULT_URL]);
    refuseWebhookWrites('webhooks', 'update', FAULT_NEW_URL);
    $events = collectSentryEvents();

    $this->withToken($token)->patchJson("/api/v1/webhooks/{$webhook->id}", ['url' => FAULT_NEW_URL])->assertStatus(500);

    expect($events)->toHaveCount(1)
        ->and($events[0])->toContain('"method":"PATCH"');
    expectWebhookFaultHidesValues($events[0], $webhook->id);
});

test('Sentry gets a fault while sending without the secret and the body', function (): void {
    $webhook = Webhook::factory()->create(['secret' => FAULT_SECRET, 'url' => FAULT_URL]);
    $delivery = WebhookDelivery::factory()->create(['webhook_id' => $webhook->id, 'body' => json_encode(['text' => FAULT_TEXT])]);
    $events = collectSentryEvents();
    Exceptions::fake();

    runWebhookJob(new DeliverWebhook($delivery->fresh(), $delivery->run_id, manual: true));
    $fault = Exceptions::reported()[0];
    SentrySdk::getCurrentHub()->captureException($fault);

    expect($events)->toHaveCount(1);

    foreach ([$events[0], (string) $fault] as $text) {
        expect($text)->toContain('The webhook secret is malformed.')
            ->not->toContain(substr(FAULT_SECRET, 0, 12))
            ->not->toContain(FAULT_URL)
            ->not->toContain(FAULT_TEXT);
    }
});

test('Sentry still gets the request and arguments of a fault elsewhere', function (): void {
    $events = collectSentryEvents();
    $fail = fn (string $argument) => throw new RuntimeException('elsewhere');

    Route::post('/fault-elsewhere', fn () => $fail('an argument'));
    $this->postJson('/fault-elsewhere', ['field' => 'a value'])->assertStatus(500);

    expect($events)->toHaveCount(1)
        ->and($events[0])->toContain('a value')->toContain('an argument');
});
