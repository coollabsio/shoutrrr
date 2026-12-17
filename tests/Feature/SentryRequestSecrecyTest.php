<?php

declare(strict_types=1);

use App\Support\SentryScrubber;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Sentry\Event;
use Sentry\Laravel\EventHandler as SentryEventHandler;
use Sentry\Laravel\Tracing\EventHandler as SentryTracingEventHandler;
use Sentry\Laravel\Tracing\Middleware as TracingMiddleware;
use Sentry\SentrySdk;

/*
 * A password-reset link, an invitation and a share link carry their token in
 * the path. Sentry sends the incoming URL with every transaction and with every
 * error, and a later request names the page it came from in its Referer.
 */

/**
 * Collect Sentry events, transactions included, for every request from now on.
 *
 * @return ArrayObject<int, string>
 */
function collectSentryTransactions(): ArrayObject
{
    $events = collectSentryEvents();
    SentrySdk::getCurrentHub()->getClient()?->getOptions()->setTracesSampleRate(1.0);
    app(Kernel::class)->prependMiddleware(TracingMiddleware::class);
    // Subscribed at boot only when Sentry is set up: they mark the route matched and name the transaction after it.
    (new SentryEventHandler(app(), (array) config('sentry')))->subscribe(app('events'));
    (new SentryTracingEventHandler((array) config('sentry.tracing')))->subscribe(app('events'));

    return $events;
}

test('a page with a token in its path reaches Sentry without the token', function (string $path): void {
    $token = Str::random(64);
    $events = collectSentryTransactions();

    $this->get(str_replace('{token}', $token, $path).'?email=ada%40example.com');

    expect($events)->not->toBeEmpty()
        ->and(implode("\n", (array) $events))->toContain('"transaction"')->toContain('{token}')
        ->not->toContain($token);
})->with([
    'a password reset' => '/reset-password/{token}',
    'an invitation' => '/invitation/{token}',
    'a share link' => '/share/{token}',
]);

test('a fault after a reset link reaches Sentry without the token in its referer', function (): void {
    $token = Str::random(64);
    $xsrf = Str::random(40);
    $events = collectSentryEvents();
    Route::post('/fault-after-reset', fn () => throw new RuntimeException('fault after reset'));

    $this->withHeaders([
        'Referer' => url("/reset-password/{$token}?email=ada%40example.com"),
        'Origin' => url('/'),
        'X-XSRF-TOKEN' => $xsrf,
    ])->postJson('/fault-after-reset', ['field' => 'a value'])->assertStatus(500);

    expect($events)->toHaveCount(1)
        ->and($events[0])->toContain('fault after reset')->toContain('reset-password')
        ->not->toContain($token)->not->toContain($xsrf);
});

test('a request body sent as text reaches Sentry without its secrets', function (string $body): void {
    $event = Event::createEvent()->setRequest(['url' => 'https://app.test/hook', 'data' => $body]);

    $data = SentryScrubber::beforeSend($event)->getRequest()['data'] ?? null;

    expect(json_encode($data))->not->toContain('hunter2');
})->with([
    'a form' => 'password=hunter2&email=ada%40example.com',
    'JSON' => '{"password":"hunter2","email":"ada@example.com"}',
    'anything else' => 'the password is hunter2',
]);
