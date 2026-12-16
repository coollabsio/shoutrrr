<?php

declare(strict_types=1);

use App\Support\ValueHidingDatabaseSessionHandler;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * A new API key or webhook secret is shown once, through the session. Laravel
 * puts the values of a failed query into its exception, and for the sessions
 * table those are the session id and the whole session, secret included.
 */

beforeEach(function (): void {
    if (! file_exists(storage_path('oauth-private.key'))) {
        Artisan::call('passport:keys', ['--no-interaction' => true]);
    }

    fakeDns(['hooks.example.com' => ['93.184.216.34']]);
    config(['app.debug' => false, 'session.driver' => 'database']);
});

/**
 * A session already stored, as it is for anyone signed in.
 */
function storedSessionId(): string
{
    $id = Str::random(40);

    DB::table('sessions')->insert([
        'id' => $id,
        'payload' => base64_encode((string) json_encode(['_token' => Str::random(40)])),
        'last_activity' => time(),
    ]);

    return $id;
}

/**
 * The secrets flashed into every session the app tries to store from now on.
 *
 * @return ArrayObject<int, string>
 */
function secretsFlashedToTheSession(): ArrayObject
{
    $secrets = new ArrayObject;

    DB::beforeExecuting(function (string $sql, array $bindings) use ($secrets): void {
        foreach ($bindings as $binding) {
            $session = is_string($binding) && str_contains($sql, 'sessions') ? json_decode((string) base64_decode($binding, true), true) : null;
            $secret = is_array($session) ? ($session['flash']['plainTextApiKey'] ?? $session['flash']['webhookSecret'] ?? null) : null;

            if (is_string($secret)) {
                $secrets->append($secret);
                $secrets->append($binding);
            }
        }
    });

    return $secrets;
}

test('a session that cannot be saved keeps the new secret out of the fault', function (Closure $create): void {
    ownerActingIn();
    $sessionId = storedSessionId();
    $secrets = secretsFlashedToTheSession();
    Exceptions::fake();
    refuseWebhookWrites('sessions', 'update', $sessionId);

    $create($this->withCredentials()->withCookie((string) config('session.cookie'), $sessionId))->assertStatus(500);

    expect($secrets)->toHaveCount(2);
    Exceptions::assertReportedCount(1);
    expect(renderWebhookFault(Exceptions::reported()[0]))
        ->toContain('"sessions"')
        ->toMatch('/SQLSTATE\[(23000|23514)]/')
        ->not->toContain($secrets[0])
        ->not->toContain($secrets[1])
        ->not->toContain($sessionId);
})->with([
    // As JSON, so the error page needs no query: Postgres ends the test's transaction at the fault.
    'a new API key' => fn ($test): TestResponse => $test->postJson('/settings/workspace/api-keys', ['name' => 'CI bot', 'scope' => 'write']),
    'a new webhook' => fn ($test): TestResponse => $test->postJson('/settings/workspace/webhooks', ['name' => 'n8n', 'url' => 'https://hooks.example.com/in', 'events' => ['post.failed']]),
])->skip(fn (): bool => DB::getDriverName() === 'mysql', 'refuseWebhookWrites has no MySQL trigger yet.');

test('the database session still stores and reads what is flashed', function (): void {
    ownerActingIn();
    $sessionId = storedSessionId();
    $this->withCookie((string) config('session.cookie'), $sessionId);

    $this->post('/settings/workspace/webhooks', ['name' => 'n8n', 'url' => 'https://hooks.example.com/in', 'events' => ['post.failed']])->assertRedirect();
    $stored = json_decode((string) base64_decode((string) DB::table('sessions')->where('id', $sessionId)->value('payload')), true);

    expect(app('session')->driver()->getHandler())->toBeInstanceOf(ValueHidingDatabaseSessionHandler::class)
        ->and($stored['flash']['webhookSecret'] ?? null)->toBeString()->not->toBeEmpty();

    $this->get('/settings/workspace/webhooks')
        ->assertInertia(fn ($page) => $page->where('flash.webhookSecret', $stored['flash']['webhookSecret']));
});
