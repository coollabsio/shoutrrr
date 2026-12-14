<?php

declare(strict_types=1);

use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Services\Webhooks\WebhookSender;
use App\Services\Webhooks\WebhookSigner;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    fakeDns(['hooks.example.com' => ['93.184.216.34']]);
});

function sendWebhookTo(?Webhook $webhook = null): array
{
    $webhook ??= Webhook::factory()->create();
    $delivery = WebhookDelivery::factory()->create(['webhook_id' => $webhook->id, 'body' => '{"a":"é"}']);

    return [app(WebhookSender::class)->send($webhook, $delivery), $webhook, $delivery];
}

test('sends the stored body with standard headers', function (): void {
    Http::fake(['*' => Http::response('ok', 200)]);

    [$attempt, $webhook, $delivery] = sendWebhookTo();

    expect($attempt->succeeded())->toBeTrue();

    Http::assertSent(function (Request $request) use ($webhook, $delivery): bool {
        $timestamp = (int) $request->header('webhook-timestamp')[0];
        $expected = app(WebhookSigner::class)->sign($webhook->signingSecrets(), $delivery->id, $timestamp, $delivery->body);

        return $request->url() === 'https://hooks.example.com/in'
            && $request->body() === $delivery->body
            && $request->header('webhook-id') === [$delivery->id]
            && $request->header('webhook-signature') === [$expected]
            && abs($timestamp - time()) < 5
            && $request->header('Content-Type') === ['application/json']
            && str_starts_with($request->header('User-Agent')[0], 'Shoutrrr-Webhooks/');
    });
});

test('only 2xx succeeds', function (int $code, bool $ok): void {
    Http::fake(['*' => Http::response('', $code)]);

    [$attempt] = sendWebhookTo();

    expect($attempt->succeeded())->toBe($ok)
        ->and($attempt->status)->toBe($code)
        ->and($attempt->error)->toBe($ok ? null : "Returned HTTP {$code}.");
})->with([[200, true], [204, true], [302, false], [404, false], [500, false]]);

test('a 410 is reported as gone', function (): void {
    Http::fake(['*' => Http::response('', 410)]);

    expect(sendWebhookTo()[0]->gone())->toBeTrue();
});

test('reads Retry-After in seconds or as a date', function (): void {
    Http::fake(['*' => Http::sequence()
        ->push('', 429, ['Retry-After' => '120'])
        ->push('', 503, ['Retry-After' => gmdate('D, d M Y H:i:s \G\M\T', time() + 3600)])
        ->push('', 429, ['Retry-After' => '999999'])
        ->push('', 500, ['Retry-After' => '120'])
        ->push('', 429),
    ]);

    expect(sendWebhookTo()[0]->retryAfterSeconds)->toBe(120)
        ->and(sendWebhookTo()[0]->retryAfterSeconds)->toBeBetween(3590, 3600)
        ->and(sendWebhookTo()[0]->retryAfterSeconds)->toBe(86400)
        ->and(sendWebhookTo()[0]->retryAfterSeconds)->toBeNull()
        ->and(sendWebhookTo()[0]->retryAfterSeconds)->toBeNull();
});

test('keeps at most 1 KB of the response', function (): void {
    Http::fake(['*' => Http::response(str_repeat('a', 5000), 500)]);

    expect(strlen((string) sendWebhookTo()[0]->excerpt))->toBe(1024);
});

test('a binary response is stored safely', function (): void {
    Http::fake(['*' => Http::response("\x00\xff\xfe", 500)]);

    [$attempt, , $delivery] = sendWebhookTo();

    expect(mb_check_encoding((string) $attempt->excerpt, 'UTF-8'))->toBeTrue()
        ->and($attempt->excerpt)->not->toContain("\x00");

    $delivery->update(['response_excerpt' => $attempt->excerpt]);
    expect($delivery->fresh()->response_excerpt)->toBe($attempt->excerpt);
});

test('an address that turns private is refused at send time', function (): void {
    Http::fake();
    fakeDns(['hooks.example.com' => ['10.0.0.5']]);

    [$attempt] = sendWebhookTo();

    Http::assertNothingSent();
    expect($attempt->status)->toBeNull()
        ->and($attempt->succeeded())->toBeFalse()
        ->and($attempt->error)->toBe('That host resolves to a private or reserved address.');
});

test('a network error never exposes the URL', function (): void {
    Http::fake(fn () => throw new ConnectionException('cURL error 7: Failed to connect to https://hooks.example.com/in?token=abc'));

    [$attempt] = sendWebhookTo();

    expect($attempt->status)->toBeNull()
        ->and($attempt->error)->toBe('Could not connect.');
});

test('a timeout is reported with the configured seconds', function (): void {
    Http::fake(fn () => throw new ConnectionException(
        'cURL error 28: Operation timed out for https://hooks.example.com/in?token=abc',
    ));

    [$attempt] = sendWebhookTo();

    expect($attempt->error)->toBe('Timed out after 5 seconds.');
});

test('URL rules', function (): void {
    fakeDns(['hooks.example.com' => ['93.184.216.34'], 'n8n.internal' => ['10.0.0.9']]);
    $sender = app(WebhookSender::class);

    $refused = [
        'http://hooks.example.com/in' => 'Webhook URLs must use https.',
        'ftp://hooks.example.com/in' => 'Webhook URLs must use https.',
        'https://user:pass@hooks.example.com/in' => 'Webhook URLs cannot contain a username or password.',
        'https:/in' => 'Webhook URL has no host.',
        'https:///in' => 'That URL is not valid.',
        'https://n8n.internal/in' => 'That host is not allowed.',
        'https://127.0.0.1/in' => 'That host resolves to a private or reserved address.',
    ];

    foreach ($refused as $url => $message) {
        expect(fn () => $sender->assertAllowedUrl($url))->toThrow(RuntimeException::class, $message);
    }

    $sender->assertAllowedUrl('https://hooks.example.com/in');

    config(['webhooks.allow_private_networks' => true]);
    $sender->assertAllowedUrl('http://n8n.internal:5678/x');
    expect(fn () => $sender->assertAllowedUrl('http://u:p@n8n.internal:5678/x'))
        ->toThrow(RuntimeException::class, 'Webhook URLs cannot contain a username or password.');
});

test('a 200 with a large body counts as delivered', function (): void {
    $router = tempnam(sys_get_temp_dir(), 'router').'.php';
    file_put_contents($router, '<?php http_response_code(200); echo str_repeat("x", 5 * 1024 * 1024);');

    $server = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr((string) stream_socket_get_name($server, false), strrpos((string) stream_socket_get_name($server, false), ':') + 1);
    fclose($server);

    $process = proc_open(['php', '-S', "127.0.0.1:{$port}", $router], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);

    try {
        for ($i = 0; $i < 50 && ! @fsockopen('127.0.0.1', $port); $i++) {
            usleep(100_000);
        }

        config(['webhooks.allow_private_networks' => true, 'webhooks.timeout' => 20]);
        $webhook = Webhook::factory()->create(['url' => "http://127.0.0.1:{$port}/in"]);

        [$attempt] = sendWebhookTo($webhook);

        expect($attempt->succeeded())->toBeTrue()
            ->and($attempt->status)->toBe(200)
            ->and(strlen((string) $attempt->excerpt))->toBeLessThanOrEqual(1024)
            ->and($attempt->error)->toBeNull();
    } finally {
        proc_terminate($process);
        proc_close($process);
        @unlink($router);
    }
});
