<?php

declare(strict_types=1);

use App\Enums\WebhookDeliveryStatus;
use App\Enums\WebhookEvent;
use App\Jobs\DeliverWebhook;
use App\Models\IdempotencyKey;
use App\Models\User;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

beforeEach(function (): void {
    fakeDns([
        'hooks.example.com' => ['93.184.216.34'],
        'new.example.com' => ['93.184.216.35'],
        'internal.example.com' => ['10.0.0.5'],
    ]);
    Queue::fake();
});

const WEBHOOK_READS = [
    'list' => ['GET', 'webhooks'],
    'show' => ['GET', 'webhooks/{id}'],
    'deliveries' => ['GET', 'webhooks/{id}/deliveries'],
    'delivery' => ['GET', 'webhooks/{id}/deliveries/{deliveryId}'],
];

const WEBHOOK_WRITES = [
    'create' => ['POST', 'webhooks'],
    'update' => ['PATCH', 'webhooks/{id}'],
    'delete' => ['DELETE', 'webhooks/{id}'],
    'rotate' => ['POST', 'webhooks/{id}/rotate-secret'],
    'test' => ['POST', 'webhooks/{id}/test'],
    'resend' => ['POST', 'webhooks/{id}/deliveries/{deliveryId}/resend'],
];

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function webhookInput(array $overrides = []): array
{
    return ['name' => 'n8n', 'url' => 'https://hooks.example.com/in?key=1', 'events' => ['post.published', 'post.failed'], ...$overrides];
}

/**
 * @param  array<string, string>  $headers
 */
function callWebhookRoute(string $token, string $method, string $path, string $webhookId, string $deliveryId, array $headers = []): TestResponse
{
    return test()->withToken($token)->json(
        $method,
        '/api/v1/'.strtr($path, ['{id}' => $webhookId, '{deliveryId}' => $deliveryId]),
        $method === 'GET' ? [] : webhookInput(),
        $headers,
    );
}

test('the route datasets cover every webhook route', function (): void {
    $registered = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route): bool => preg_match('#^api/v1/webhooks(/|$)#', $route->uri()) === 1)
        ->map(fn ($route): string => $route->methods()[0].' '.Str::after($route->uri(), 'api/v1/'))
        ->sort()->values()->all();
    $covered = collect([...WEBHOOK_READS, ...WEBHOOK_WRITES])->map(fn (array $route): string => implode(' ', $route))->sort()->values()->all();

    expect($covered)->toBe($registered);
});

test('create returns the secret once', function (): void {
    [$user, , $token] = issuedKey();

    $created = $this->withToken($token)->postJson('/api/v1/webhooks', webhookInput())
        ->assertCreated()
        ->assertJsonPath('webhook.name', 'n8n')
        ->assertJsonPath('webhook.url', 'https://hooks.example.com/in?key=1')
        ->assertJsonPath('webhook.events', ['post.published', 'post.failed'])
        ->assertJsonPath('webhook.enabled', true)
        ->assertJsonPath('webhook.status', 'working')
        ->assertJsonPath('webhook.created_by', ['name' => $user->name, 'is_member' => true]);

    $webhook = Webhook::query()->sole();
    expect($created->json('secret'))->toStartWith('whsec_')->toBe($webhook->secret)
        ->and(array_keys($created->json()))->toBe(['webhook', 'secret'])
        ->and(array_keys($created->json('webhook')))->toBe([
            'id', 'name', 'url', 'events', 'enabled', 'status', 'disabled_reason', 'disabled_at', 'failing_since', 'last_delivered_at', 'created_by', 'created_at',
        ]);

    $delivery = WebhookDelivery::factory()->delivered()->create(['webhook_id' => $webhook->id]);

    foreach ([
        ['GET', 'webhooks'],
        ['GET', 'webhooks/{id}'],
        ['PATCH', 'webhooks/{id}'],
        ['GET', 'webhooks/{id}/deliveries'],
        ['GET', 'webhooks/{id}/deliveries/{deliveryId}'],
        ['POST', 'webhooks/{id}/test'],
        ['POST', 'webhooks/{id}/deliveries/{deliveryId}/resend'],
    ] as [$method, $path]) {
        $response = callWebhookRoute($token, $method, $path, $webhook->id, $delivery->id)->assertSuccessful();

        expect($response->getContent())->not->toContain('whsec_')->not->toContain('secret');
    }
});

test('create and rotate are not stored for replay', function (): void {
    [, , $token] = issuedKey();
    $headers = ['Idempotency-Key' => 'same-key'];

    $first = $this->withToken($token)->postJson('/api/v1/webhooks', webhookInput(), $headers)->assertCreated();
    $second = $this->withToken($token)->postJson('/api/v1/webhooks', webhookInput(), $headers)->assertCreated();
    expect($second->json('secret'))->not->toBe($first->json('secret'))
        ->and(Webhook::query()->count())->toBe(2);

    $path = "/api/v1/webhooks/{$first->json('webhook.id')}/rotate-secret";
    $rotated = $this->withToken($token)->postJson($path, [], $headers)->assertOk();
    $again = $this->withToken($token)->postJson($path, [], $headers)->assertOk();
    expect($rotated->json('secret'))->toStartWith('whsec_')
        ->and($again->json('secret'))->not->toBe($rotated->json('secret'))
        ->and(Webhook::query()->findOrFail($first->json('webhook.id'))->secret)->toBe($again->json('secret'))
        ->and(array_keys($rotated->json()))->toBe(['webhook', 'secret']);

    // The store does work on the writes next to them, and still holds no secret.
    $this->withToken($token)->patchJson("/api/v1/webhooks/{$first->json('webhook.id')}", ['name' => 'x'], $headers)->assertOk();
    expect(IdempotencyKey::query()->count())->toBe(1)
        ->and(DB::table('api_idempotency_keys')->where('response_body', 'like', '%whsec_%')->count())->toBe(0);
});

test('refuses bad input with 422', function (array $input, string $field, string $message): void {
    [, $workspace, $token] = issuedKey();

    $this->withToken($token)->postJson('/api/v1/webhooks', webhookInput($input))
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$field => $message]);

    $webhook = Webhook::factory()->for($workspace)->create(['url' => 'https://hooks.example.com/in']);
    $this->withToken($token)->patchJson("/api/v1/webhooks/{$webhook->id}", $input)
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$field => $message]);

    expect(Webhook::query()->sole()->only(['name', 'url', 'events']))->toBe($webhook->only(['name', 'url', 'events']));
})->with([
    'http URL' => [['url' => 'http://hooks.example.com/in'], 'url', 'Webhook URLs must use https.'],
    'private address' => [['url' => 'https://internal.example.com/in'], 'url', 'That host resolves to a private or reserved address.'],
    'credentials in URL' => [['url' => 'https://user:pass@hooks.example.com/in'], 'url', 'Webhook URLs cannot contain a username or password.'],
    'long URL' => [['url' => 'https://hooks.example.com/'.str_repeat('a', 2048)], 'url', 'The url field must not be greater than 2048 characters.'],
    'blank name' => [['name' => ''], 'name', 'The name field is required.'],
    'long name' => [['name' => str_repeat('a', 101)], 'name', 'The name field must not be greater than 100 characters.'],
    'empty events' => [['events' => []], 'events', 'The events field is required.'],
    'repeated event' => [['events' => ['post.failed', 'post.failed']], 'events.0', 'The events.0 field has a duplicate value.'],
    'webhook.test' => [['events' => ['webhook.test']], 'events.0', 'The selected events.0 is invalid.'],
    'unknown event' => [['events' => ['post.published', 'post.liked']], 'events.1', 'The selected events.1 is invalid.'],
]);

test('an 11th webhook is refused', function (): void {
    [, $workspace, $token] = issuedKey();
    Webhook::factory()->count(9)->for($workspace)->create();
    Webhook::factory()->count(3)->create();

    $this->withToken($token)->postJson('/api/v1/webhooks', webhookInput())->assertCreated();
    $this->withToken($token)->postJson('/api/v1/webhooks', webhookInput())
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['name' => 'A workspace can have up to 10 webhooks.']);

    expect(Webhook::query()->where('workspace_id', $workspace->id)->count())->toBe(10);
});

test('lists webhooks newest first with their state and who added them', function (): void {
    [$user, $workspace, $token] = issuedKey('read');
    $gone = User::factory()->create();
    $this->freezeSecond();
    $oldest = Webhook::factory()->for($workspace)->off()->create(['created_at' => now()->subDays(2), 'created_by_user_id' => $gone->id]);
    $newest = Webhook::factory()->for($workspace)->create(['created_by_user_id' => $user->id]);
    $middle = Webhook::factory()->for($workspace)->failingSince(now()->subHour())->create(['created_at' => now()->subDay(), 'created_by_user_id' => null]);

    $this->withToken($token)->getJson('/api/v1/webhooks')
        ->assertOk()
        ->assertJsonPath('data.*.id', [$newest->id, $middle->id, $oldest->id])
        ->assertJsonPath('data.*.status', ['working', 'failing', 'off'])
        ->assertJsonPath('data.*.created_by', [
            ['name' => $user->name, 'is_member' => true],
            null,
            ['name' => $gone->name, 'is_member' => false],
        ])
        ->assertJsonPath('data.1.failing_since', now()->subHour()->toIso8601String())
        ->assertJsonPath('data.2.enabled', false)
        ->assertJsonPath('data.2.disabled_reason', 'manual')
        ->assertJsonPath('data.2.disabled_at', now()->toIso8601String());
});

test('listing takes the same queries for any number of webhooks', function (): void {
    [, $workspace, $token] = issuedKey('read');

    expectSteadyWebhookQueries($workspace, fn (): TestResponse => $this->withToken($token)->getJson('/api/v1/webhooks')->assertOk());
});

test('PATCH changes only what is sent', function (): void {
    [, $workspace, $token] = issuedKey();
    $webhook = Webhook::factory()->for($workspace)->failingSince(now()->subDay())->create();
    $before = Webhook::query()->findOrFail($webhook->id)->getAttributes();

    $this->withToken($token)->patchJson("/api/v1/webhooks/{$webhook->id}", ['name' => 'Renamed'])
        ->assertOk()
        ->assertJsonPath('webhook.name', 'Renamed')
        ->assertJsonPath('webhook.status', 'failing');
    expect(Webhook::query()->findOrFail($webhook->id)->getAttributes())
        ->toBe([...$before, 'name' => 'Renamed', 'updated_at' => Webhook::query()->findOrFail($webhook->id)->getRawOriginal('updated_at')]);

    $this->withToken($token)->patchJson("/api/v1/webhooks/{$webhook->id}", ['events' => ['message.received'], 'enabled' => false])
        ->assertOk()
        ->assertJsonPath('webhook.name', 'Renamed')
        ->assertJsonPath('webhook.events', ['message.received'])
        ->assertJsonPath('webhook.enabled', false)
        ->assertJsonPath('webhook.status', 'off');

    $this->withToken($token)->patchJson("/api/v1/webhooks/{$webhook->id}", ['url' => 'https://new.example.com/in', 'enabled' => true])
        ->assertOk()
        ->assertJsonPath('webhook.url', 'https://new.example.com/in')
        ->assertJsonPath('webhook.status', 'working');
});

test('delete removes the webhook and its log', function (): void {
    [, $workspace, $token] = issuedKey();
    $webhook = Webhook::factory()->for($workspace)->create();
    WebhookDelivery::factory()->create(['webhook_id' => $webhook->id]);

    $this->withToken($token)->deleteJson("/api/v1/webhooks/{$webhook->id}")
        ->assertOk()
        ->assertExactJson(['deleted' => true, 'id' => $webhook->id]);

    expect(Webhook::query()->count())->toBe(0)
        ->and(WebhookDelivery::query()->count())->toBe(0);
});

test('deliveries page, filter and hide bodies; one delivery includes its body', function (): void {
    [, $workspace, $token] = issuedKey('read');
    $this->freezeSecond();
    $webhook = Webhook::factory()->for($workspace)->create();
    $otherWebhook = Webhook::factory()->for($workspace)->create();
    WebhookDelivery::factory()->create(['webhook_id' => $otherWebhook->id]);
    $deliver = fn (string $state, int $minutesAgo, WebhookEvent $event, int $idSuffix): WebhookDelivery => WebhookDelivery::factory()->{$state}()->create([
        'id' => "019b0000-0000-7000-8000-00000000000{$idSuffix}",
        'webhook_id' => $webhook->id,
        'event' => $event,
        'created_at' => now()->subMinutes($minutesAgo),
        'body' => '{"type":"message.received","data":{"text":"private words"}}',
        'response_excerpt' => 'their answer',
    ]);
    $third = $deliver('failed', 1, WebhookEvent::PostPublished, 1);
    // Same moment on either side of the page break: the id decides.
    $first = $deliver('delivered', 2, WebhookEvent::MessageReceived, 2);
    $second = $deliver('failed', 2, WebhookEvent::MessageReceived, 3);
    $url = "/api/v1/webhooks/{$webhook->id}/deliveries";

    $page = $this->withToken($token)->getJson("{$url}?limit=2")
        ->assertOk()
        ->assertJsonPath('data.*.id', [$third->id, $second->id])
        ->assertJsonPath('has_more', true);
    expect(array_keys($page->json('data.0')))->toBe([
        'id', 'webhook_id', 'event', 'status', 'attempts', 'response_status', 'error', 'duration_ms', 'next_attempt_at', 'delivered_at', 'created_at',
    ])->and($page->getContent())->not->toContain('private words')->not->toContain('their answer');

    $this->withToken($token)->getJson("{$url}?limit=2&cursor={$page->json('next_cursor')}")
        ->assertOk()
        ->assertJsonPath('data.*.id', [$first->id])
        ->assertJsonPath('next_cursor', null)
        ->assertJsonPath('has_more', false);

    $this->withToken($token)->getJson("{$url}?status=failed&event=message.received")
        ->assertOk()->assertJsonPath('data.*.id', [$second->id]);
    $this->withToken($token)->getJson("{$url}?status=sent")->assertUnprocessable()->assertJsonValidationErrors('status');
    $this->withToken($token)->getJson("{$url}?event=nope")->assertUnprocessable()->assertJsonValidationErrors('event');
    $this->withToken($token)->getJson("{$url}?limit=101")->assertUnprocessable()->assertJsonValidationErrors('limit');

    $this->withToken($token)->getJson("{$url}/{$second->id}")
        ->assertOk()
        ->assertExactJson(['delivery' => [
            'id' => $second->id,
            'webhook_id' => $webhook->id,
            'event' => 'message.received',
            'status' => 'failed',
            'attempts' => 8,
            'response_status' => 500,
            'error' => 'Returned HTTP 500.',
            'duration_ms' => null,
            'next_attempt_at' => null,
            'delivered_at' => null,
            'created_at' => now()->subMinutes(2)->toIso8601String(),
            'body' => ['type' => 'message.received', 'data' => ['text' => 'private words']],
            'response_excerpt' => 'their answer',
        ]]);
});

test('a cursor from another list is 422', function (): void {
    [, $workspace, $token] = issuedKey('read');
    $webhook = Webhook::factory()->for($workspace)->create();
    $cursor = (new Cursor(['last_message_at' => now()->toDateTimeString(), 'id' => fake()->uuid()]))->encode();

    $this->withToken($token)->getJson("/api/v1/webhooks/{$webhook->id}/deliveries?cursor={$cursor}")
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['cursor' => 'This cursor was not issued by this list.']);
});

test('refused for members without the permission', function (string $method, string $path): void {
    [$user, $workspace, $token] = issuedKey();
    $workspace->members()->where('user_id', $user->id)->update(['role' => 'member']);
    $webhook = Webhook::factory()->for($workspace)->create();
    $delivery = WebhookDelivery::factory()->failed()->create(['webhook_id' => $webhook->id]);

    callWebhookRoute($token, $method, $path, $webhook->id, $delivery->id)
        ->assertForbidden()
        ->assertJsonPath('message', 'This action is unauthorized.');

    // The answer is the same for ids that don't exist, so it doesn't tell which ones do.
    callWebhookRoute($token, $method, $path, (string) Str::uuid(), (string) Str::uuid())->assertForbidden();
    callWebhookRoute($token, $method, $path, 'not-a-uuid', 'not-a-uuid')->assertForbidden();

    expect(Webhook::query()->sole()->getAttributes())->toEqual($webhook->fresh()->getAttributes())
        ->and($delivery->fresh()->status)->toBe(WebhookDeliveryStatus::Failed)
        ->and(WebhookDelivery::query()->count())->toBe(1);
    Queue::assertNothingPushed();
})->with([...WEBHOOK_READS, ...WEBHOOK_WRITES]);

test('refused for read-scoped keys', function (string $method, string $path): void {
    [, $workspace, $token] = issuedKey('read');
    $webhook = Webhook::factory()->for($workspace)->create();
    $delivery = WebhookDelivery::factory()->failed()->create(['webhook_id' => $webhook->id]);

    callWebhookRoute($token, $method, $path, $webhook->id, $delivery->id)
        ->assertForbidden()
        ->assertJsonPath('message', 'This API key is read-only.');

    expect(Webhook::query()->count())->toBe(1);
    Queue::assertNothingPushed();
})->with(WEBHOOK_WRITES);

test("another workspace's webhook or delivery is 404, as is a malformed id", function (string $method, string $path): void {
    [, $workspace, $token] = issuedKey();
    $own = Webhook::factory()->for($workspace)->create();
    $foreign = WebhookDelivery::factory()->failed()->create();
    $webhookIsMissing = 'No webhook with that id exists in this workspace.';

    callWebhookRoute($token, $method, $path, $foreign->webhook_id, $foreign->id)->assertNotFound()->assertJsonPath('message', $webhookIsMissing);
    callWebhookRoute($token, $method, $path, 'not-a-uuid', $foreign->id)->assertNotFound()->assertJsonPath('message', $webhookIsMissing);

    if (str_contains($path, '{deliveryId}')) {
        $sibling = WebhookDelivery::factory()->failed()->create(['webhook_id' => Webhook::factory()->for($workspace)]);

        foreach ([$foreign->id, $sibling->id, 'not-a-uuid'] as $deliveryId) {
            callWebhookRoute($token, $method, $path, $own->id, $deliveryId)
                ->assertNotFound()
                ->assertJsonPath('message', 'No delivery with that id exists for this webhook.');
        }
    }

    expect($foreign->fresh()->status)->toBe(WebhookDeliveryStatus::Failed);
    Queue::assertNothingPushed();
})->with(array_filter([...WEBHOOK_READS, ...WEBHOOK_WRITES], fn (array $route): bool => str_contains($route[1], '{id}')));

test('test and resend queue one send and return the delivery', function (): void {
    [, $workspace, $token] = issuedKey();
    $webhook = Webhook::factory()->for($workspace)->create();
    $delivery = WebhookDelivery::factory()->failed()->create(['webhook_id' => $webhook->id]);

    $this->withToken($token)->postJson("/api/v1/webhooks/{$webhook->id}/test")
        ->assertStatus(202)
        ->assertJsonPath('delivery.event', 'webhook.test')
        ->assertJsonPath('delivery.status', 'pending')
        ->assertJsonMissingPath('delivery.body');
    $this->withToken($token)->postJson("/api/v1/webhooks/{$webhook->id}/test")
        ->assertConflict()
        ->assertExactJson(['message' => 'A test is already waiting to be sent.']);
    $this->withToken($token)->postJson("/api/v1/webhooks/{$webhook->id}/deliveries/{$delivery->id}/resend")
        ->assertStatus(202)
        ->assertJsonPath('delivery.id', $delivery->id)
        ->assertJsonPath('delivery.status', 'pending');
    Queue::assertPushed(DeliverWebhook::class, 2);

    $this->withToken($token)->postJson("/api/v1/webhooks/{$webhook->id}/deliveries/{$delivery->id}/resend")
        ->assertConflict()
        ->assertJsonPath('message', 'This delivery is already waiting to be sent.');
    Queue::assertPushed(DeliverWebhook::class, 2);
});

test('resend and test are 409 while the webhook is off', function (string $method, string $path): void {
    [, $workspace, $token] = issuedKey();
    $webhook = Webhook::factory()->for($workspace)->off()->create();
    $delivery = WebhookDelivery::factory()->failed()->create(['webhook_id' => $webhook->id]);
    $headers = ['Idempotency-Key' => 'retry-me'];

    callWebhookRoute($token, $method, $path, $webhook->id, $delivery->id, $headers)
        ->assertConflict()
        ->assertExactJson(['message' => 'This webhook is turned off. Turn it on first.']);
    Queue::assertNothingPushed();

    // Nothing was sent, so the same key works once the webhook is on; after that it replays.
    $this->withToken($token)->patchJson("/api/v1/webhooks/{$webhook->id}", ['enabled' => true])->assertOk();
    callWebhookRoute($token, $method, $path, $webhook->id, $delivery->id, $headers)->assertStatus(202);
    callWebhookRoute($token, $method, $path, $webhook->id, $delivery->id, $headers)->assertStatus(202)->assertHeader('Idempotent-Replayed', 'true');
    Queue::assertPushed(DeliverWebhook::class, 1);
})->with(['test' => WEBHOOK_WRITES['test'], 'resend' => WEBHOOK_WRITES['resend']]);

test('a send that cannot be queued frees its Idempotency-Key', function (string $method, string $path): void {
    Exceptions::fake();
    [, $workspace, $token] = issuedKey();
    $webhook = Webhook::factory()->for($workspace)->create();
    $delivery = WebhookDelivery::factory()->failed()->create(['webhook_id' => $webhook->id]);
    $fake = Queue::getFacadeRoot();
    Queue::shouldReceive('connection')->once()->andThrow(new RuntimeException('queue is down'));
    $headers = ['Idempotency-Key' => 'retry-me'];

    callWebhookRoute($token, $method, $path, $webhook->id, $delivery->id, $headers)
        ->assertStatus(202)
        ->assertJsonPath('delivery.status', 'failed')
        ->assertJsonPath('delivery.error', 'Could not be queued.');

    Queue::swap($fake);
    callWebhookRoute($token, $method, $path, $webhook->id, $delivery->id, $headers)
        ->assertStatus(202)
        ->assertHeaderMissing('Idempotent-Replayed')
        ->assertJsonPath('delivery.status', 'pending');
})->with(['test' => WEBHOOK_WRITES['test'], 'resend' => WEBHOOK_WRITES['resend']]);

test('sends count against the key\'s rate limit', function (string $method, string $path): void {
    [, $workspace, $token] = issuedKey();
    $delivery = WebhookDelivery::factory()->failed()->create(['webhook_id' => Webhook::factory()->for($workspace)]);

    callWebhookRoute($token, $method, $path, $delivery->webhook_id, $delivery->id)
        ->assertStatus(202)
        ->assertHeader('X-RateLimit-Limit', '60')
        ->assertHeader('X-RateLimit-Remaining', '59');
})->with(['test' => WEBHOOK_WRITES['test'], 'resend' => WEBHOOK_WRITES['resend']]);
