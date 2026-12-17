<?php

declare(strict_types=1);

use App\Enums\Platform;
use App\Models\ConnectedAccount;
use App\Models\ConnectedAccountSecret;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Sentry\Breadcrumb;
use Sentry\Laravel\Features\HttpClientIntegration;
use Sentry\SentrySdk;
use Sentry\Tracing\TransactionContext;

/*
 * Meta's Graph APIs take the access token, and for an exchange the app secret,
 * in the query string. Nothing that leaves the request may carry them.
 */

/**
 * A Threads account inside the sweep's window, holding a token made up here so
 * that it is not in the source lines Sentry sends along.
 *
 * @return array{0: ConnectedAccount, 1: string}
 */
function threadsAccountDueForRefresh(): array
{
    $token = 'TH'.Str::random(60);
    $account = ConnectedAccount::factory()->create(['platform' => Platform::Threads->value, 'token_expires_at' => now()->addHour()]);
    ConnectedAccountSecret::factory()->create(['connected_account_id' => $account->id, 'access_token' => $token]);

    return [$account, $token];
}

/**
 * Collect Sentry events, with the breadcrumbs and spans it records for the HTTP client.
 *
 * @return ArrayObject<int, string>
 */
function collectSentryEventsWithHttpCalls(): ArrayObject
{
    $events = collectSentryEvents();
    app(HttpClientIntegration::class)->boot();

    return $events;
}

test('a refused threads refresh reaches Sentry without the token', function (): void {
    [$account, $token] = threadsAccountDueForRefresh();
    $events = collectSentryEventsWithHttpCalls();
    Http::fake(['https://graph.threads.net/refresh_access_token*' => Http::response(['error' => ['message' => 'Session expired']], 400)]);

    $this->artisan('accounts:refresh-tokens')->assertExitCode(0);

    expect($events)->toHaveCount(1)
        ->and($events[0])->toContain('refresh_access_token')->toContain('grant_type=th_refresh_token')
        ->not->toContain($token)
        ->and((string) $account->fresh()->refresh_failure_reason)->toContain('Session expired')->not->toContain($token);
});

test('a threads refresh that cannot connect logs no token', function (): void {
    [$account, $token] = threadsAccountDueForRefresh();
    $events = collectSentryEventsWithHttpCalls();
    $logged = [];
    Log::listen(function ($message) use (&$logged): void {
        $logged[] = $message->message.json_encode($message->context);
    });
    // A real connection failure, so the message is the one cURL and Guzzle write.
    Http::globalRequestMiddleware(fn ($request) => $request->withUri($request->getUri()->withScheme('http')->withHost('127.0.0.1')->withPort(1)));

    $this->artisan('accounts:refresh-tokens')->assertExitCode(0);

    expect(implode("\n", $logged))->toContain('cURL error')->toContain('refresh_access_token')->not->toContain($token)
        ->and($events)->toHaveCount(0)
        ->and($account->fresh()->refresh_failure_reason)->toBeNull();
});

test('a traced graph call reaches Sentry without the secrets in its query', function (): void {
    $token = 'EA'.Str::random(60);
    $appSecret = Str::random(32);
    $events = collectSentryEventsWithHttpCalls();
    Http::fake(['https://graph.facebook.com/*' => Http::response(['id' => '1'])]);
    $hub = SentrySdk::getCurrentHub();
    $hub->getClient()?->getOptions()->setTracesSampleRate(1.0);
    $transaction = $hub->startTransaction(TransactionContext::make()->setName('graph call')->setSampled(true));
    $hub->setSpan($transaction);

    Http::get('https://graph.facebook.com/v21.0/oauth/access_token', [
        'grant_type' => 'fb_exchange_token',
        'client_secret' => $appSecret,
        'fb_exchange_token' => $token,
        'fields' => 'id',
    ]);
    $transaction->finish();

    expect($events)->toHaveCount(1)
        ->and($events[0])->toContain('grant_type=fb_exchange_token')->toContain('fields=id')
        ->not->toContain($token)->not->toContain($appSecret);
});

test('a signed media url reaches Sentry without its signature', function (string $name): void {
    $signature = Str::random(64);
    $events = collectSentryEventsWithHttpCalls();
    Http::fake(['https://media.example.com/*' => Http::response('image')]);
    $hub = SentrySdk::getCurrentHub();
    $hub->getClient()?->getOptions()->setTracesSampleRate(1.0);
    $transaction = $hub->startTransaction(TransactionContext::make()->setName('media import')->setSampled(true));
    $hub->setSpan($transaction);

    Http::get("https://media.example.com/a.png?X-Amz-Expires=300&{$name}={$signature}");
    $transaction->finish();
    report(new RuntimeException('After the import.'));

    // The transaction carries the span, the error the breadcrumb.
    expect($events)->toHaveCount(2);

    foreach ($events as $event) {
        expect($event)->toContain('media.example.com')->toContain('X-Amz-Expires=300')->not->toContain($signature);
    }
})->with(['X-Amz-Signature', 'X-Goog-Signature', 'signature']);

test('a graph call that fails reaches Sentry without the token it was given', function (): void {
    $token = 'EA'.Str::random(60);
    $events = collectSentryEventsWithHttpCalls();
    Http::fake(fn () => throw new ConnectionException('Timed out'));

    try {
        Http::get('https://graph.facebook.com/v21.0/me/accounts', ['access_token' => $token, 'fields' => 'id']);
    } catch (ConnectionException $exception) {
        report($exception);
    }

    expect($events)->toHaveCount(1)
        ->and($events[0])->toContain('Timed out')->toContain('fields')
        ->not->toContain($token);
});

test('a fault reaches Sentry without the passwords, codes and tokens of the request', function (): void {
    $password = Str::random(24);
    $code = Str::random(30);
    $bearer = Str::random(40);
    $events = collectSentryEvents();
    Route::post('/fault-with-secrets', fn () => throw new RuntimeException('fault with secrets'));

    $this->withToken($bearer)
        ->postJson("/fault-with-secrets?code={$code}&page=2", [
            'email' => 'ada@example.com',
            'password' => $password,
            'app_password' => $password,
            'recovery_code' => $code,
            'field' => 'a value',
        ])
        ->assertStatus(500);

    // Only the request: the test client's own frames hold the body it was given.
    $items = array_map(fn (string $line): mixed => json_decode($line, true), explode("\n", $events[0]));
    $request = json_encode(array_column(array_filter($items, 'is_array'), 'request'), JSON_UNESCAPED_SLASHES);
    expect($events)->toHaveCount(1)
        ->and($request)->toContain('a value')->toContain('page=2')->toContain('ada@example.com')
        ->not->toContain($password)->not->toContain($code)->not->toContain($bearer);
});

test('an argument holding a url with a token in its query reaches Sentry without the token', function (): void {
    $token = 'EA'.Str::random(60);
    $events = collectSentryEvents();
    $follow = fn (string $next) => throw new RuntimeException('paging failed');

    try {
        $follow("https://graph.facebook.com/v25.0/me/accounts?access_token={$token}&after=cursor2");
    } catch (RuntimeException $exception) {
        report($exception);
    }

    expect($events)->toHaveCount(1)
        ->and($events[0])->toContain('after=cursor2')->not->toContain($token);
});

test('a log breadcrumb reaches Sentry without its secret context', function (): void {
    $sessionId = Str::random(40);
    $events = collectSentryEvents();

    SentrySdk::getCurrentHub()->addBreadcrumb(new Breadcrumb(Breadcrumb::LEVEL_WARNING, Breadcrumb::TYPE_DEFAULT, 'log.warning', 'Meta OAuth callback failed.', [
        'session_id' => $sessionId,
        'has_code' => true,
    ]));
    report(new RuntimeException('a later fault'));

    expect($events)->toHaveCount(1)
        ->and($events[0])->toContain('Meta OAuth callback failed.')->toContain('has_code')
        ->not->toContain($sessionId);
});
