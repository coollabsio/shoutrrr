<?php

use App\Enums\WebhookEvent;
use App\Services\Webhooks\WebhookSigner;
use App\Support\InstanceSettings;
use Illuminate\Support\Facades\Process;

test('openapi spec is publicly reachable without a bearer token', function (): void {
    $response = $this->getJson('/api/v1/openapi.json');

    $response->assertOk();

    $spec = $response->json();

    expect($spec)->toBeArray();
    expect($spec['openapi'])->toBeString()->toStartWith('3.');
});

test('openapi spec documents the real api/v1 paths', function (): void {
    $paths = $this->getJson('/api/v1/openapi.json')->json('paths');

    expect($paths)->toBeArray()->not->toBeEmpty();

    $keys = array_keys($paths);

    expect(collect($keys)->contains(fn (string $path): bool => str_contains($path, 'posts')))->toBeTrue();
    expect(collect($keys)->contains(
        fn (string $path): bool => str_contains($path, 'connected-accounts') || str_contains($path, 'account-sets')
    ))->toBeTrue();
});

test('openapi spec declares a bearer security scheme', function (): void {
    $schemes = $this->getJson('/api/v1/openapi.json')->json('components.securitySchemes');

    expect($schemes)->toBeArray()->not->toBeEmpty();

    $hasBearerScheme = collect($schemes)->contains(
        fn (array $scheme): bool => ($scheme['type'] ?? null) === 'http' && ($scheme['scheme'] ?? null) === 'bearer'
    );

    expect($hasBearerScheme)->toBeTrue();
});

test('openapi spec documents the video upload endpoints', function (): void {
    $paths = $this->getJson('/api/v1/openapi.json')->json('paths');

    expect($paths)->toHaveKeys(['/media/video/upload-url', '/media/video']);
});

test('openapi spec documents the readiness check endpoint', function (): void {
    $paths = $this->getJson('/api/v1/openapi.json')->json('paths');

    expect($paths)->toHaveKey('/posts/{id}/check');
});

test('openapi spec explains publish refusals and idempotency', function (): void {
    $spec = json_encode($this->getJson('/api/v1/openapi.json')->json(), JSON_THROW_ON_ERROR);

    expect($spec)->toContain('402')
        ->toContain('Idempotency-Key')
        ->toContain('X-RateLimit-Remaining');
});

test('openapi spec offers the Idempotency-Key header on writes only', function (): void {
    $paths = $this->getJson('/api/v1/openapi.json')->json('paths');
    $headerNames = fn (array $operation): array => collect($operation['parameters'] ?? [])
        ->where('in', 'header')->pluck('name')->all();

    expect($headerNames($paths['/posts']['post']))->toContain('Idempotency-Key')
        ->and($headerNames($paths['/posts/{id}/publish']['post']))->toContain('Idempotency-Key')
        ->and($headerNames($paths['/posts']['get']))->not->toContain('Idempotency-Key');
});

test('openapi spec documents every analytics, comment and conversation route', function (): void {
    $paths = $this->getJson('/api/v1/openapi.json')->json('paths');

    expect($paths)->toHaveKeys([
        '/analytics/summary',
        '/analytics/accounts',
        '/analytics/posts',
        '/analytics/best-times',
        '/posts/{id}/metrics',
        '/comment-threads',
        '/comment-threads/{id}',
        '/comment-threads/read-all',
        '/comment-threads/{id}/read',
        '/comment-threads/{id}/archive',
        '/comments/{id}/replies',
        '/comments/{id}/like',
        '/comments/{id}',
        '/conversations',
        '/conversations/{id}/messages',
        '/conversations/{id}/read',
        '/conversations/{id}/archive',
    ]);
});

test('openapi spec offers Idempotency-Key on comment replies and explains the send retry rule', function (): void {
    $response = $this->getJson('/api/v1/openapi.json');
    $paths = $response->json('paths');
    $headerNames = collect($paths['/comments/{id}/replies']['post']['parameters'] ?? [])
        ->where('in', 'header')->pluck('name')->all();

    expect($headerNames)->toContain('Idempotency-Key')
        ->and($response->json('info.description'))->toContain('may have reached the platform');
});

test('openapi spec documents webhooks', function (): void {
    $spec = $this->getJson('/api/v1/openapi.json')->json();
    $methods = fn (string $path): array => array_keys($spec['paths'][$path] ?? []);

    expect($methods('/webhooks'))->toEqualCanonicalizing(['get', 'post'])
        ->and($methods('/webhooks/{id}'))->toEqualCanonicalizing(['get', 'patch', 'delete'])
        ->and($methods('/webhooks/{id}/rotate-secret'))->toBe(['post'])
        ->and($methods('/webhooks/{id}/test'))->toBe(['post'])
        ->and($methods('/webhooks/{id}/deliveries'))->toBe(['get'])
        ->and($methods('/webhooks/{id}/deliveries/{deliveryId}'))->toBe(['get'])
        ->and($methods('/webhooks/{id}/deliveries/{deliveryId}/resend'))->toBe(['post']);

    $description = $spec['info']['description'];

    foreach (WebhookEvent::cases() as $event) {
        expect($description)->toContain("`{$event->value}`");
    }

    expect($description)
        ->toContain('`webhook-id`')
        ->toContain('`webhook-timestamp`')
        ->toContain('`webhook-signature`')
        ->toContain('at least once')
        ->toContain('Order is not guaranteed')
        ->toContain('Comments and direct messages are not instant')
        ->toContain('written by strangers');
});

test('openapi spec describes the webhook limits the code applies', function (): void {
    config(['webhooks.timeout' => 7]);
    $description = $this->getJson('/api/v1/openapi.json')->json('info.description');

    expect(config('webhooks.retry_minutes'))->toBe([1, 5, 30, 120, 360, 720, 1440])
        ->and(config('webhooks.seconds_per_minute_per_webhook'))->toBe(10)
        ->and(config('webhooks.retention_days'))->toBe(30)
        ->and($description)
        ->toContain('1 minute, 5 minutes, 30 minutes, 2 hours, 6 hours, 12 hours and 24 hours')
        ->toContain('give up after 8 tries, or 3 days after the event')
        ->toContain('within 7 seconds')
        ->toContain('10 seconds per minute')
        ->toContain('kept for 30 days');
});

test('openapi spec says that tests and resends never turn a webhook off', function (): void {
    expect($this->getJson('/api/v1/openapi.json')->json('info.description'))
        ->toContain('Tests and resends never count towards this: not even a `410` to one of them turns the webhook off.');
});

test('openapi spec names the webhook events this server has switched off', function (): void {
    $description = fn (): string => $this->getJson('/api/v1/openapi.json')->json('info.description');
    $rule = 'You can still subscribe to the events of a feature that is switched off, but none are sent while it is.';

    expect($description())->toContain($rule)->not->toContain('Switched off on this server')->not->toContain('{switched_off}');

    app(InstanceSettings::class)->update(['engagement_enabled' => false]);
    expect($description())->toContain("{$rule} Switched off on this server now: `comment.received`.");

    app(InstanceSettings::class)->update(['messages_enabled' => false]);
    expect($description())->toContain("{$rule} Switched off on this server now: `comment.received`, `message.received`.");
});

test('openapi spec does not offer Idempotency-Key where the response carries a webhook secret', function (): void {
    $paths = $this->getJson('/api/v1/openapi.json')->json('paths');
    $headerNames = fn (array $operation): array => collect($operation['parameters'] ?? [])
        ->where('in', 'header')->pluck('name')->all();

    expect($headerNames($paths['/webhooks']['post']))->not->toContain('Idempotency-Key')
        ->and($headerNames($paths['/webhooks/{id}/rotate-secret']['post']))->not->toContain('Idempotency-Key')
        ->and($headerNames($paths['/webhooks/{id}']['patch']))->toContain('Idempotency-Key')
        ->and($headerNames($paths['/webhooks/{id}/test']['post']))->toContain('Idempotency-Key');
});

test('the signature check in the openapi spec accepts our signatures and nothing else', function (): void {
    $description = $this->getJson('/api/v1/openapi.json')->json('info.description');
    expect(preg_match('/```js\n(.+?)\n```/s', $description, $match))->toBe(1);

    $secret = WebhookSigner::newSecret();
    $oldSecret = WebhookSigner::newSecret();
    $body = '{"text":"héllo"}';
    $call = function (int $timestamp, string $sentBody) use ($secret, $oldSecret, $body): string {
        return json_encode([$secret, [
            'webhook-id' => 'msg_1',
            'webhook-timestamp' => (string) $timestamp,
            'webhook-signature' => app(WebhookSigner::class)->sign([$oldSecret, $secret], 'msg_1', $timestamp, $body),
        ], $sentBody], JSON_THROW_ON_ERROR);
    };

    $script = $match[1]."\nconsole.log(JSON.stringify(["
        .implode(',', [$call(time(), $body), $call(time(), '{"text":"other"}'), $call(time() - 600, $body)])
        .'].map((args) => isFromShoutrrr(...args))));';
    $result = Process::input($script)->run(['node', '--input-type=module', '-']);

    expect($result->output())->toBe("[true,false,false]\n");
})->skip(fn (): bool => ! Process::run(['sh', '-c', 'command -v node'])->successful(), 'node is not installed');
