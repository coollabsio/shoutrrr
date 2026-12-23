<?php

declare(strict_types=1);

use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Services\Webhooks\WebhookSender;
use App\Services\Webhooks\WebhookSigner;
use App\Support\AppVersion;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;
use Sentry\Breadcrumb;
use Sentry\SentrySdk;
use Sentry\Tracing\TransactionContext;

beforeEach(function (): void {
    fakeDns(['hooks.example.com' => ['93.184.216.34']]);
});

afterEach(fn () => AppVersion::fake(null));

function sendWebhookTo(?Webhook $webhook = null): array
{
    $webhook ??= Webhook::factory()->create();
    $delivery = WebhookDelivery::factory()->create(['webhook_id' => $webhook->id, 'body' => '{"a":"é"}']);

    return [app(WebhookSender::class)->send($webhook, $delivery), $webhook, $delivery];
}

test('sends the stored body with standard headers', function (): void {
    Http::fake(['*' => Http::response('ok', 200)]);
    AppVersion::fake('v1.5.0');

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
            && $request->header('User-Agent') === ['Shoutrrr-Webhooks/v1.5.0'];
    });
});

test('the user agent names the version only when it is known', function (string $version, string $expected): void {
    Http::fake(['*' => Http::response('ok', 200)]);
    AppVersion::fake($version);

    sendWebhookTo();

    Http::assertSent(fn (Request $request): bool => $request->header('User-Agent') === [$expected]);
})->with([
    'known' => ['v1.5.0', 'Shoutrrr-Webhooks/v1.5.0'],
    'unknown' => ['', 'Shoutrrr-Webhooks'],
]);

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

    expect(sendWebhookTo()[0]->excerpt)->toBe(str_repeat('a', 1024));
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

const WEBHOOK_LOG_ROUTER = '$h = getallheaders(); $h["_uri"] = $_SERVER["REQUEST_URI"]; file_put_contents(getenv("ROUTER_LOG"), json_encode($h)."\\n", FILE_APPEND);';

function sendWebhookToLocalPort(int $port): array
{
    fakeDns(['pinned.test' => ['127.0.0.1']]);
    config(['webhooks.allow_private_networks' => true]);

    return sendWebhookTo(Webhook::factory()->create(['url' => "http://pinned.test:{$port}/in?token=abc"]));
}

test('a 200 with a large body counts as delivered', function (): void {
    $server = startLocalHttpServer('http_response_code(200); echo str_repeat("x", 5 * 1024 * 1024);');

    try {
        [$attempt] = sendWebhookToLocalPort($server['port']);

        expect($attempt->succeeded())->toBeTrue()
            ->and($attempt->status)->toBe(200)
            ->and(strlen((string) $attempt->excerpt))->toBe(1024)
            ->and($attempt->error)->toBeNull();
    } finally {
        ($server['stop'])();
    }
});

test('the connection goes to the address the guard validated', function (): void {
    $server = startLocalHttpServer(WEBHOOK_LOG_ROUTER.' echo "target";');

    try {
        [$attempt] = sendWebhookToLocalPort($server['port']);

        expect($attempt->excerpt)->toBe('target')
            ->and(($server['requests'])())->toHaveCount(1);
    } finally {
        ($server['stop'])();
    }
});

test('a proxy environment variable cannot bypass the address pin', function (): void {
    $target = startLocalHttpServer('echo "target";');
    $proxy = startLocalHttpServer('echo "proxy";');
    $previous = [getenv('http_proxy'), getenv('HTTP_PROXY')];

    try {
        putenv("http_proxy=http://127.0.0.1:{$proxy['port']}");
        putenv("HTTP_PROXY=http://127.0.0.1:{$proxy['port']}");

        [$attempt] = sendWebhookToLocalPort($target['port']);

        expect($attempt->excerpt)->toBe('target');
    } finally {
        putenv($previous[0] === false ? 'http_proxy' : "http_proxy={$previous[0]}");
        putenv($previous[1] === false ? 'HTTP_PROXY' : "HTTP_PROXY={$previous[1]}");
        ($target['stop'])();
        ($proxy['stop'])();
    }
});

test('a compressed body is neither requested nor expanded', function (): void {
    $server = startLocalHttpServer(WEBHOOK_LOG_ROUTER.' header("Content-Encoding: gzip"); echo gzencode(str_repeat("a", 5 * 1024 * 1024));');

    try {
        [$attempt] = sendWebhookToLocalPort($server['port']);
        $requests = ($server['requests'])();

        expect($attempt->succeeded())->toBeTrue()
            ->and($attempt->excerpt)->not->toStartWith('aaaa')
            ->and($requests)->toHaveCount(1)
            ->and($requests[0])->not->toHaveKey('accept-encoding');
    } finally {
        ($server['stop'])();
    }
});

test('a 200 whose body stalls past the timeout counts as delivered', function (): void {
    $server = startLocalHttpServer('header("Content-Length: 1000"); echo "partial"; flush(); sleep(3);');

    try {
        config(['webhooks.timeout' => 1]);
        [$attempt] = sendWebhookToLocalPort($server['port']);

        expect($attempt->succeeded())->toBeTrue()
            ->and($attempt->status)->toBe(200)
            ->and($attempt->durationMs)->toBeLessThan(2500);
    } finally {
        ($server['stop'])();
    }
});

test('a redirect is a failure and is not followed', function (): void {
    $elsewhere = startLocalHttpServer(WEBHOOK_LOG_ROUTER);
    $server = startLocalHttpServer('header("Location: http://127.0.0.1:'.$elsewhere['port'].'/next", true, 302);');

    try {
        [$attempt] = sendWebhookToLocalPort($server['port']);

        expect($attempt->status)->toBe(302)
            ->and($attempt->succeeded())->toBeFalse()
            ->and($attempt->error)->toBe('Returned HTTP 302.')
            ->and(($elsewhere['requests'])())->toBe([]);
    } finally {
        ($server['stop'])();
        ($elsewhere['stop'])();
    }
});

test('Retry-After accepts only whole seconds or an HTTP date', function (string $value): void {
    Http::fake(['*' => Http::response('', 429, ['Retry-After' => $value])]);

    expect(sendWebhookTo()[0]->retryAfterSeconds)->toBeNull();
})->with(['-5', '+5', '5.5', 'tomorrow', '1 hour', '']);

test('an undecryptable secret surfaces instead of being reported as a failed request', function (): void {
    Http::fake();
    $webhook = Webhook::factory()->create();
    DB::table('webhooks')->where('id', $webhook->id)->update(['secret' => 'not-encrypted']);
    $delivery = WebhookDelivery::factory()->create(['webhook_id' => $webhook->id]);

    expect(fn () => app(WebhookSender::class)->send($webhook->fresh(), $delivery))->toThrow(DecryptException::class);
    Http::assertNothingSent();
});

test('a send adds no tracing headers and leaves Sentry nothing to record', function (): void {
    Http::globalRequestMiddleware(fn (RequestInterface $request) => $request
        ->withHeader('sentry-trace', 'abc')
        ->withHeader('baggage', 'sentry-environment=testing'));

    $hub = SentrySdk::getCurrentHub();
    $transaction = $hub->startTransaction(new TransactionContext('test'));
    $hub->setSpan($transaction);
    $spanDuringSend = 'unset';
    $breadcrumbDuringSend = 'unset';

    Http::fake(function () use ($hub, &$spanDuringSend, &$breadcrumbDuringSend) {
        $spanDuringSend = $hub->getSpan();
        $breadcrumbDuringSend = call_user_func(config('sentry.before_breadcrumb'), new Breadcrumb('info', 'http', 'http'));

        return Http::response('ok');
    });

    sendWebhookTo();

    expect($spanDuringSend)->toBeNull()
        ->and($breadcrumbDuringSend)->toBeNull()
        ->and($hub->getSpan())->toBe($transaction)
        ->and(call_user_func(config('sentry.before_breadcrumb'), new Breadcrumb('info', 'http', 'http')))->toBeInstanceOf(Breadcrumb::class);

    Http::assertSent(fn (Request $request): bool => ! $request->hasHeader('sentry-trace') && ! $request->hasHeader('baggage'));
});

test('a 410 with a body past the read cap still reports gone', function (): void {
    $server = startLocalHttpServer('http_response_code(410); echo str_repeat("x", 200 * 1024);');

    try {
        [$attempt] = sendWebhookToLocalPort($server['port']);

        expect($attempt->status)->toBe(410)
            ->and($attempt->gone())->toBeTrue()
            ->and($attempt->error)->toBe('Returned HTTP 410.');
    } finally {
        ($server['stop'])();
    }
});

test('a 429 whose body stalls keeps its Retry-After', function (): void {
    $server = startLocalHttpServer('http_response_code(429); header("Retry-After: 7"); header("Content-Length: 1000"); echo "partial"; flush(); sleep(3);');

    try {
        config(['webhooks.timeout' => 1]);
        [$attempt] = sendWebhookToLocalPort($server['port']);

        expect($attempt->status)->toBe(429)
            ->and($attempt->retryAfterSeconds)->toBe(7);
    } finally {
        ($server['stop'])();
    }
});

test('a 500 whose body is cut short keeps its status', function (): void {
    $server = startLocalHttpServer('http_response_code(500); header("Content-Length: 1000"); echo "partial"; flush(); exit;');

    try {
        [$attempt] = sendWebhookToLocalPort($server['port']);

        expect($attempt->status)->toBe(500)
            ->and($attempt->error)->toBe('Returned HTTP 500.');
    } finally {
        ($server['stop'])();
    }
});
