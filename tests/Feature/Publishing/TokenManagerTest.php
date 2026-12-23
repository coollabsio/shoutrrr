<?php

use App\Enums\ConnectedAccountStatus;
use App\Enums\Platform;
use App\Exceptions\TokenRefreshException;
use App\Exceptions\TransientTokenRefreshException;
use App\Models\ConnectedAccount;
use App\Models\ConnectedAccountSecret;
use App\Services\Atproto\DPoP;
use App\Services\ConnectedAccounts\Threads\ThreadsTokenExchanger;
use App\Services\Publishing\TokenManager;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

test('fresh returns existing credentials when token is not near expiry', function () {
    $account = ConnectedAccount::factory()->create([
        'platform' => Platform::X->value,
        'token_expires_at' => now()->addHour(),
    ]);
    ConnectedAccountSecret::factory()->create([
        'connected_account_id' => $account->id,
        'access_token' => 'still-good',
    ]);

    Http::fake();

    $creds = app(TokenManager::class)->fresh($account->fresh());

    expect($creds['access_token'])->toBe('still-good');
    Http::assertNothingSent();
});

test('fresh returns the stored facebook page token without attempting a refresh', function () {
    // Page tokens don't expire and have no refresh token, so a null expiry must
    // NOT fall through to the generic OAuth refresh path (which would POST an
    // empty refresh_token to the LinkedIn endpoint and flip the account).
    $account = ConnectedAccount::factory()->create([
        'platform' => Platform::Facebook->value,
        'token_expires_at' => null,
    ]);
    ConnectedAccountSecret::factory()->create([
        'connected_account_id' => $account->id,
        'access_token' => 'page-token',
    ]);

    Http::fake();

    $creds = app(TokenManager::class)->fresh($account->fresh(), force: true);

    expect($creds['access_token'])->toBe('page-token')
        ->and($account->fresh()->status)->not->toBe(ConnectedAccountStatus::NeedsAttention);
    Http::assertNothingSent();
});

test('fresh returns the stored instagram page token without attempting a refresh', function () {
    $account = ConnectedAccount::factory()->create([
        'platform' => Platform::Instagram->value,
        'token_expires_at' => null,
    ]);
    ConnectedAccountSecret::factory()->create([
        'connected_account_id' => $account->id,
        'access_token' => 'ig-page-token',
    ]);

    Http::fake();

    $creds = app(TokenManager::class)->fresh($account->fresh(), force: true);

    expect($creds['access_token'])->toBe('ig-page-token')
        ->and($account->fresh()->status)->not->toBe(ConnectedAccountStatus::NeedsAttention);
    Http::assertNothingSent();
});

test('fresh refreshes an expired oauth token and persists it', function () {
    $account = ConnectedAccount::factory()->create([
        'platform' => Platform::X->value,
        'token_expires_at' => now()->subMinute(),
    ]);
    ConnectedAccountSecret::factory()->create([
        'connected_account_id' => $account->id,
        'access_token' => 'old',
        'refresh_token' => 'refresh-old',
    ]);

    Http::fake([
        'https://api.twitter.com/2/oauth2/token' => Http::response([
            'access_token' => 'new-access',
            'refresh_token' => 'new-refresh',
            'expires_in' => 7200,
        ]),
    ]);

    $creds = app(TokenManager::class)->fresh($account->fresh());

    expect($creds['access_token'])->toBe('new-access');

    $account->refresh();
    expect($account->secret->access_token)->toBe('new-access')
        ->and($account->secret->refresh_token)->toBe('new-refresh')
        ->and($account->last_refreshed_at)->not->toBeNull();
});

test('fresh uses a token refreshed by another worker instead of refreshing again', function () {
    $account = ConnectedAccount::factory()->create([
        'platform' => Platform::X->value,
        'token_expires_at' => now()->subMinute(),
    ]);
    ConnectedAccountSecret::factory()->create([
        'connected_account_id' => $account->id,
        'access_token' => 'old',
        'refresh_token' => 'refresh-old',
    ]);

    $staleAccount = $account->fresh();

    $account->forceFill([
        'token_expires_at' => now()->addHour(),
        'last_refreshed_at' => now(),
    ])->save();
    $account->secret->forceFill([
        'access_token' => 'fresh-from-worker',
        'refresh_token' => 'rotated-by-worker',
    ])->save();

    Http::fake([
        'https://api.twitter.com/2/oauth2/token' => Http::response([
            'access_token' => 'unnecessary-refresh',
            'refresh_token' => 'unnecessary-rotation',
            'expires_in' => 7200,
        ]),
    ]);

    $creds = app(TokenManager::class)->fresh($staleAccount);

    expect($creds['access_token'])->toBe('fresh-from-worker')
        ->and($account->fresh()->secret->refresh_token)->toBe('rotated-by-worker');

    Http::assertNothingSent();
});

test('fresh flips status and throws on refresh failure', function () {
    $account = ConnectedAccount::factory()->create([
        'platform' => Platform::X->value,
        'token_expires_at' => now()->subMinute(),
    ]);
    ConnectedAccountSecret::factory()->create([
        'connected_account_id' => $account->id,
        'refresh_token' => 'bad',
    ]);

    Http::fake(['https://api.twitter.com/2/oauth2/token' => Http::response([], 400)]);

    expect(fn () => app(TokenManager::class)->fresh($account->fresh()))
        ->toThrow(TokenRefreshException::class);

    expect($account->fresh()->status)->toBe(ConnectedAccountStatus::NeedsAttention);
});

test('x token refresh authenticates with http basic auth (confidential client)', function () {
    config()->set('services.x.client_id', 'cid');
    config()->set('services.x.client_secret', 'csecret');

    $account = ConnectedAccount::factory()->create([
        'platform' => Platform::X->value,
        'token_expires_at' => now()->subMinute(),
    ]);
    ConnectedAccountSecret::factory()->create([
        'connected_account_id' => $account->id,
        'access_token' => 'old',
        'refresh_token' => 'refresh-old',
    ]);

    Http::fake([
        'https://api.twitter.com/2/oauth2/token' => Http::response([
            'access_token' => 'new-access',
            'expires_in' => 7200,
        ]),
    ]);

    app(TokenManager::class)->fresh($account->fresh());

    // X is a confidential client: credentials go in the Authorization header
    // (Basic), with client_id also in the body, and NO client_secret in the body.
    Http::assertSent(fn ($request) => $request->url() === 'https://api.twitter.com/2/oauth2/token'
        && $request->hasHeader('Authorization', 'Basic '.base64_encode('cid:csecret'))
        && $request['client_id'] === 'cid'
        && ! isset($request['client_secret']));
});

test('linkedin token refresh sends credentials in the body', function () {
    config()->set('services.linkedin-openid.client_id', 'lid');
    config()->set('services.linkedin-openid.client_secret', 'lsecret');

    $account = ConnectedAccount::factory()->create([
        'platform' => Platform::LinkedIn->value,
        'token_expires_at' => now()->subMinute(),
    ]);
    ConnectedAccountSecret::factory()->create([
        'connected_account_id' => $account->id,
        'refresh_token' => 'refresh-old',
    ]);

    Http::fake([
        'https://www.linkedin.com/oauth/v2/accessToken' => Http::response([
            'access_token' => 'new-access',
            'expires_in' => 3600,
        ]),
    ]);

    app(TokenManager::class)->fresh($account->fresh());

    Http::assertSent(fn ($request) => $request['client_id'] === 'lid'
        && $request['client_secret'] === 'lsecret'
        && ! $request->hasHeader('Authorization'));
});

test('linkedin page token refresh uses the dedicated community management app credentials', function () {
    // Org accounts are minted by the separate pages app, so their refresh must
    // send THAT app's credentials — the personal `linkedin-openid` client would
    // be rejected by LinkedIn as a mismatched client for the refresh token.
    config()->set('services.linkedin-openid.client_id', 'personal-id');
    config()->set('services.linkedin-openid.client_secret', 'personal-secret');
    config()->set('services.linkedin-pages.client_id', 'pages-id');
    config()->set('services.linkedin-pages.client_secret', 'pages-secret');

    $account = ConnectedAccount::factory()->create([
        'platform' => Platform::LinkedIn->value,
        'token_expires_at' => now()->subMinute(),
        'capabilities' => ['linkedin_account_type' => 'organization'],
    ]);
    ConnectedAccountSecret::factory()->create([
        'connected_account_id' => $account->id,
        'refresh_token' => 'refresh-old',
    ]);

    Http::fake([
        'https://www.linkedin.com/oauth/v2/accessToken' => Http::response([
            'access_token' => 'new-access',
            'expires_in' => 3600,
        ]),
    ]);

    app(TokenManager::class)->fresh($account->fresh());

    Http::assertSent(fn ($request) => $request['client_id'] === 'pages-id'
        && $request['client_secret'] === 'pages-secret');
});

test('fresh refreshes the bluesky session before publishing and persists the new tokens', function () {
    $account = ConnectedAccount::factory()->bluesky()->create(['token_expires_at' => null]);
    ConnectedAccountSecret::factory()->create([
        'connected_account_id' => $account->id,
        'app_password' => 'app-pass',
        'session' => ['accessJwt' => 'stale-jwt', 'refreshJwt' => 'rjwt', 'pds' => 'https://bsky.social'],
    ]);

    Http::fake([
        'https://bsky.social/xrpc/com.atproto.server.refreshSession' => Http::response([
            'accessJwt' => 'fresh-jwt',
            'refreshJwt' => 'fresh-rjwt',
        ]),
    ]);

    $creds = app(TokenManager::class)->fresh($account->fresh());

    // The stale accessJwt is replaced with the refreshed one, never reused.
    expect($creds['session']['accessJwt'])->toBe('fresh-jwt')
        ->and($creds['app_password'])->toBe('app-pass');

    // refreshSession authenticates with the refreshJwt as the bearer token.
    Http::assertSent(fn ($request) => $request->url() === 'https://bsky.social/xrpc/com.atproto.server.refreshSession'
        && $request->hasHeader('Authorization', 'Bearer rjwt'));

    // The new pair is persisted so the next publish starts from a valid token.
    $account->refresh();
    expect($account->secret->session['accessJwt'])->toBe('fresh-jwt')
        ->and($account->secret->session['refreshJwt'])->toBe('fresh-rjwt')
        ->and($account->last_refreshed_at)->not->toBeNull();
});

test('bluesky app-password refresh serializes under the per-account lock', function () {
    // Regression: the app-password path used to refresh with no lock. Concurrent
    // pollers (DM inbox, auto-repost) then consumed the same single-use refreshJwt,
    // 400'd the loser, fell back to createSession, and hammered Bluesky's login
    // rate limit until healthy accounts flipped to needs-attention. ATProto's
    // guidance (XRPC spec, bluesky-social/atproto#3637) is to serialize refreshes
    // per session, so the refresh must run inside the per-account lock.
    $account = ConnectedAccount::factory()->bluesky()->create(['token_expires_at' => null]);
    ConnectedAccountSecret::factory()->create([
        'connected_account_id' => $account->id,
        'app_password' => 'app-pass',
        'session' => ['accessJwt' => 'stale-jwt', 'refreshJwt' => 'rjwt', 'pds' => 'https://bsky.social'],
    ]);

    Http::fake([
        'https://bsky.social/xrpc/com.atproto.server.refreshSession' => Http::response([
            'accessJwt' => 'fresh-jwt',
            'refreshJwt' => 'fresh-rjwt',
        ]),
    ]);

    $lock = Mockery::mock(Lock::class);
    $lock->shouldReceive('block')->once()
        ->with(10, Mockery::type('Closure'))
        ->andReturnUsing(fn (int $seconds, Closure $callback) => $callback());
    Cache::partialMock()->shouldReceive('lock')->once()
        ->with("connected-account-token-refresh:{$account->id}", 120)
        ->andReturn($lock);

    $creds = app(TokenManager::class)->fresh($account->fresh());

    expect($creds['session']['accessJwt'])->toBe('fresh-jwt')
        ->and($account->fresh()->status)->toBe(ConnectedAccountStatus::Active);
});

test('fresh re-reads the rotated bluesky session under the lock before refreshing', function () {
    // The refresh must run against the session read INSIDE the lock, not a stale copy
    // captured before it was acquired. To prove the reload happens after acquisition,
    // a concurrent worker rotates the refreshJwt from within the mocked block()
    // callback — only a lock-scoped reload picks it up.
    $account = ConnectedAccount::factory()->bluesky()->create(['token_expires_at' => null]);
    ConnectedAccountSecret::factory()->create([
        'connected_account_id' => $account->id,
        'app_password' => 'app-pass',
        'session' => ['accessJwt' => 'stale-jwt', 'refreshJwt' => 'stale-rjwt', 'pds' => 'https://bsky.social'],
    ]);

    $staleAccount = $account->fresh();

    Http::fake([
        'https://bsky.social/xrpc/com.atproto.server.refreshSession' => Http::response([
            'accessJwt' => 'fresh-jwt',
            'refreshJwt' => 'fresh-rjwt',
        ]),
    ]);

    $lock = Mockery::mock(Lock::class);
    $lock->shouldReceive('block')->once()
        ->with(10, Mockery::type('Closure'))
        ->andReturnUsing(function (int $seconds, Closure $callback) use ($account) {
            // Another worker rotates the refreshJwt after the lock is acquired,
            // before the callback reloads the credentials.
            $account->secret->forceFill([
                'session' => ['accessJwt' => 'worker-jwt', 'refreshJwt' => 'worker-rjwt', 'pds' => 'https://bsky.social'],
            ])->save();

            return $callback();
        });
    Cache::partialMock()->shouldReceive('lock')->once()
        ->with("connected-account-token-refresh:{$account->id}", 120)
        ->andReturn($lock);

    app(TokenManager::class)->fresh($staleAccount);

    // refreshSession authenticated with the token rotated inside the lock, not the stale one.
    Http::assertSent(fn ($request) => $request->url() === 'https://bsky.social/xrpc/com.atproto.server.refreshSession'
        && $request->hasHeader('Authorization', 'Bearer worker-rjwt'));
});

test('fresh falls back to an app-password login when the refresh token has lapsed', function () {
    $account = ConnectedAccount::factory()->bluesky()->create([
        'token_expires_at' => null,
        'remote_account_id' => 'did:plc:abc123',
    ]);
    ConnectedAccountSecret::factory()->create([
        'connected_account_id' => $account->id,
        'app_password' => 'app-pass',
        'session' => ['accessJwt' => 'stale-jwt', 'refreshJwt' => 'expired-rjwt', 'pds' => 'https://bsky.social'],
    ]);

    Http::fake([
        'https://bsky.social/xrpc/com.atproto.server.refreshSession' => Http::response(['error' => 'ExpiredToken'], 400),
        'https://bsky.social/xrpc/com.atproto.server.createSession' => Http::response([
            'accessJwt' => 'login-jwt',
            'refreshJwt' => 'login-rjwt',
        ]),
    ]);

    $creds = app(TokenManager::class)->fresh($account->fresh());

    expect($creds['session']['accessJwt'])->toBe('login-jwt');

    // The login uses the DID as identifier and the stored app password.
    Http::assertSent(fn ($request) => $request->url() === 'https://bsky.social/xrpc/com.atproto.server.createSession'
        && $request['identifier'] === 'did:plc:abc123'
        && $request['password'] === 'app-pass');
});

test('fresh reuses a recently refreshed bluesky session instead of rotating again', function () {
    // The interval floor stops a burst of pollers each rotating the single-use token.
    $account = ConnectedAccount::factory()->bluesky()->create([
        'token_expires_at' => null,
        'last_refreshed_at' => now()->subMinute(),
    ]);
    ConnectedAccountSecret::factory()->create([
        'connected_account_id' => $account->id,
        'app_password' => 'app-pass',
        'session' => ['accessJwt' => 'current-jwt', 'refreshJwt' => 'rjwt', 'pds' => 'https://bsky.social'],
    ]);

    Http::fake();

    $creds = app(TokenManager::class)->fresh($account->fresh());

    expect($creds['session']['accessJwt'])->toBe('current-jwt')
        ->and($creds['app_password'])->toBe('app-pass');
    Http::assertNothingSent();
});

test('fresh forces a bluesky refresh past the interval floor when the publish retries', function () {
    // The publish retry after a 401 must bypass the floor, not reuse the rejected session.
    $account = ConnectedAccount::factory()->bluesky()->create([
        'token_expires_at' => null,
        'last_refreshed_at' => now()->subMinute(),
    ]);
    ConnectedAccountSecret::factory()->create([
        'connected_account_id' => $account->id,
        'app_password' => 'app-pass',
        'session' => ['accessJwt' => 'stale-jwt', 'refreshJwt' => 'rjwt', 'pds' => 'https://bsky.social'],
    ]);

    Http::fake([
        'https://bsky.social/xrpc/com.atproto.server.refreshSession' => Http::response([
            'accessJwt' => 'fresh-jwt',
            'refreshJwt' => 'fresh-rjwt',
        ]),
    ]);

    $creds = app(TokenManager::class)->fresh($account->fresh(), force: true);

    expect($creds['session']['accessJwt'])->toBe('fresh-jwt');
    Http::assertSent(fn ($request) => $request->url() === 'https://bsky.social/xrpc/com.atproto.server.refreshSession');
});

test('fresh refreshes a threads token via refresh_access_token and persists the new expiry', function () {
    $account = ConnectedAccount::factory()->create([
        'platform' => Platform::Threads->value,
        'token_expires_at' => now()->subMinute(),
    ]);
    ConnectedAccountSecret::factory()->create([
        'connected_account_id' => $account->id,
        'access_token' => 'old-long-token',
    ]);

    Http::fake([
        'https://graph.threads.net/refresh_access_token*' => Http::response([
            'access_token' => 'new-long-token',
            'expires_in' => 5183944,
        ]),
    ]);

    $creds = app(TokenManager::class)->fresh($account->fresh());

    expect($creds['access_token'])->toBe('new-long-token');

    Http::assertSent(fn ($request) => $request->url() === 'https://graph.threads.net/refresh_access_token?grant_type=th_refresh_token&access_token=old-long-token');

    $account->refresh();
    expect($account->secret->access_token)->toBe('new-long-token')
        ->and($account->status)->toBe(ConnectedAccountStatus::Active)
        ->and($account->last_refreshed_at)->not->toBeNull()
        ->and($account->token_expires_at->diffInDays(now(), true))->toBeGreaterThan(59);
});

test('fresh leaves a threads account active on a transient HTTP refresh failure', function (int $status) {
    $account = ConnectedAccount::factory()->create([
        'platform' => Platform::Threads->value,
        'token_expires_at' => now()->subMinute(),
    ]);
    ConnectedAccountSecret::factory()->create([
        'connected_account_id' => $account->id,
        'access_token' => 'stale-long-token',
    ]);

    Http::fake(['https://graph.threads.net/refresh_access_token*' => Http::response([], $status)]);

    expect(fn () => app(TokenManager::class)->fresh($account->fresh()))
        ->toThrow(TransientTokenRefreshException::class);

    expect($account->fresh()->status)->toBe(ConnectedAccountStatus::Active)
        ->and($account->fresh()->refresh_failed_at)->toBeNull();
})->with([429, 503]);

test('fresh leaves a threads account active on a refresh connection failure', function () {
    $account = ConnectedAccount::factory()->create([
        'platform' => Platform::Threads->value,
        'token_expires_at' => now()->subMinute(),
    ]);
    ConnectedAccountSecret::factory()->create([
        'connected_account_id' => $account->id,
        'access_token' => 'stale-long-token',
    ]);

    Http::fake(['https://graph.threads.net/refresh_access_token*' => fn () => throw new ConnectionException('Timed out')]);

    expect(fn () => app(TokenManager::class)->fresh($account->fresh()))
        ->toThrow(TransientTokenRefreshException::class);

    expect($account->fresh()->status)->toBe(ConnectedAccountStatus::Active)
        ->and($account->fresh()->refresh_failed_at)->toBeNull();
});

test('fresh does not refresh a threads token that is not near expiry', function () {
    $account = ConnectedAccount::factory()->create([
        'platform' => Platform::Threads->value,
        'token_expires_at' => now()->addDays(30),
    ]);
    ConnectedAccountSecret::factory()->create([
        'connected_account_id' => $account->id,
        'access_token' => 'still-good-long-token',
    ]);

    Http::fake();

    $creds = app(TokenManager::class)->fresh($account->fresh());

    expect($creds['access_token'])->toBe('still-good-long-token');
    Http::assertNothingSent();
});

test('fresh flips a threads account to needs-attention and throws on refresh failure', function () {
    $account = ConnectedAccount::factory()->create([
        'platform' => Platform::Threads->value,
        'token_expires_at' => now()->subMinute(),
    ]);
    ConnectedAccountSecret::factory()->create([
        'connected_account_id' => $account->id,
        'access_token' => 'stale-long-token',
    ]);

    Http::fake(['https://graph.threads.net/refresh_access_token*' => Http::response([], 400)]);

    expect(fn () => app(TokenManager::class)->fresh($account->fresh()))
        ->toThrow(TokenRefreshException::class);

    expect($account->fresh()->status)->toBe(ConnectedAccountStatus::NeedsAttention);
});

test('a long threads error is cut to fit the column', function () {
    $account = ConnectedAccount::factory()->create([
        'platform' => Platform::Threads->value,
        'token_expires_at' => now()->subMinute(),
    ]);
    ConnectedAccountSecret::factory()->create(['connected_account_id' => $account->id, 'access_token' => 'stale-long-token']);
    Http::fake(['https://graph.threads.net/refresh_access_token*' => Http::response(['error' => ['message' => str_repeat('x', 400)]], 400)]);

    expect(fn () => app(TokenManager::class)->fresh($account->fresh()))->toThrow(TokenRefreshException::class);

    $reason = (string) $account->fresh()->refresh_failure_reason;
    expect($reason)->toStartWith('Threads token refresh failed: HTTP 400: xxx')
        ->toEndWith('x...')
        ->and(mb_strlen($reason))->toBe(250);
});

test('a reason is cut to fit the column wherever it comes from', function () {
    $account = ConnectedAccount::factory()->create(['refresh_failure_reason' => str_repeat('é', 400)]);

    expect($account->fresh()->refresh_failure_reason)->toBe(str_repeat('é', 247).'...');
});

test('an unexpected error during a threads refresh is not copied into the reason', function () {
    $account = ConnectedAccount::factory()->create([
        'platform' => Platform::Threads->value,
        'token_expires_at' => now()->subMinute(),
    ]);
    ConnectedAccountSecret::factory()->create(['connected_account_id' => $account->id, 'access_token' => 'stale-long-token']);
    Http::fake(fn () => throw new RuntimeException('GET /refresh_access_token?access_token=stale-long-token broke'));

    expect(fn () => app(TokenManager::class)->fresh($account->fresh()))->toThrow(RuntimeException::class);

    expect($account->fresh()->status)->toBe(ConnectedAccountStatus::NeedsAttention)
        ->and($account->fresh()->refresh_failure_reason)->toBe('Threads token refresh failed.');
});

test('a token endpoint that nests its error still flips the account', function () {
    $account = ConnectedAccount::factory()->create([
        'platform' => Platform::LinkedIn->value,
        'token_expires_at' => now()->subMinute(),
    ]);
    ConnectedAccountSecret::factory()->create(['connected_account_id' => $account->id, 'refresh_token' => 'bad']);
    Http::fake(['https://www.linkedin.com/oauth/v2/accessToken' => Http::response(['error' => ['message' => 'Token revoked']], 400)]);

    expect(fn () => app(TokenManager::class)->fresh($account->fresh()))->toThrow(TokenRefreshException::class);

    expect($account->fresh()->status)->toBe(ConnectedAccountStatus::NeedsAttention)
        ->and($account->fresh()->refresh_failure_reason)->toBe('HTTP 400: Token revoked');
});

test('fresh leaves a bluesky app-password account active on a transient refresh failure', function (int $status) {
    $account = ConnectedAccount::factory()->bluesky()->create([
        'remote_account_id' => 'did:plc:abc123',
    ]);
    ConnectedAccountSecret::factory()->create([
        'connected_account_id' => $account->id,
        'app_password' => 'app-pass',
        'session' => ['accessJwt' => 'stale-jwt', 'refreshJwt' => 'refresh-jwt', 'pds' => 'https://bsky.social'],
    ]);

    Http::fake([
        'https://bsky.social/xrpc/com.atproto.server.refreshSession' => Http::response([], $status),
    ]);

    expect(fn () => app(TokenManager::class)->fresh($account->fresh()))
        ->toThrow(TransientTokenRefreshException::class);

    expect($account->fresh()->status)->toBe(ConnectedAccountStatus::Active)
        ->and($account->fresh()->refresh_failed_at)->toBeNull();
    Http::assertSentCount(1);
})->with([429, 503]);

test('fresh leaves a bluesky app-password account active when refresh connection fails', function () {
    $account = ConnectedAccount::factory()->bluesky()->create([
        'remote_account_id' => 'did:plc:abc123',
    ]);
    ConnectedAccountSecret::factory()->create([
        'connected_account_id' => $account->id,
        'app_password' => 'app-pass',
        'session' => ['accessJwt' => 'stale-jwt', 'refreshJwt' => 'refresh-jwt', 'pds' => 'https://bsky.social'],
    ]);

    Http::fake([
        'https://bsky.social/xrpc/com.atproto.server.refreshSession' => fn () => throw new ConnectionException('Timed out'),
    ]);

    expect(fn () => app(TokenManager::class)->fresh($account->fresh()))
        ->toThrow(TransientTokenRefreshException::class);

    expect($account->fresh()->status)->toBe(ConnectedAccountStatus::Active)
        ->and($account->fresh()->refresh_failed_at)->toBeNull();
});

test('fresh leaves a bluesky app-password account active when fallback login fails transiently', function () {
    $account = ConnectedAccount::factory()->bluesky()->create([
        'remote_account_id' => 'did:plc:abc123',
    ]);
    ConnectedAccountSecret::factory()->create([
        'connected_account_id' => $account->id,
        'app_password' => 'app-pass',
        'session' => ['accessJwt' => 'stale-jwt', 'refreshJwt' => 'expired-rjwt', 'pds' => 'https://bsky.social'],
    ]);

    Http::fake([
        'https://bsky.social/xrpc/com.atproto.server.refreshSession' => Http::response([], 400),
        'https://bsky.social/xrpc/com.atproto.server.createSession' => Http::response([], 503),
    ]);

    expect(fn () => app(TokenManager::class)->fresh($account->fresh()))
        ->toThrow(TransientTokenRefreshException::class);

    expect($account->fresh()->status)->toBe(ConnectedAccountStatus::Active)
        ->and($account->fresh()->refresh_failed_at)->toBeNull();
});

test('fresh flags the bluesky account for attention when both refresh and login fail', function () {
    $account = ConnectedAccount::factory()->bluesky()->create([
        'token_expires_at' => null,
        'remote_account_id' => 'did:plc:abc123',
    ]);
    ConnectedAccountSecret::factory()->create([
        'connected_account_id' => $account->id,
        'app_password' => 'revoked-pass',
        'session' => ['accessJwt' => 'stale-jwt', 'refreshJwt' => 'expired-rjwt', 'pds' => 'https://bsky.social'],
    ]);

    Http::fake([
        'https://bsky.social/xrpc/com.atproto.server.refreshSession' => Http::response([], 400),
        'https://bsky.social/xrpc/com.atproto.server.createSession' => Http::response(['error' => 'AuthenticationRequired'], 401),
    ]);

    app(TokenManager::class)->fresh($account->fresh());

    expect($account->fresh()->status)->toBe(ConnectedAccountStatus::NeedsAttention);
});

test('a threads refresh that answers 200 without a token keeps the old one and is retried', function (mixed $body) {
    $expiresAt = now()->addHour()->startOfSecond();
    $account = ConnectedAccount::factory()->create([
        'platform' => Platform::Threads->value,
        'token_expires_at' => $expiresAt,
    ]);
    ConnectedAccountSecret::factory()->create(['connected_account_id' => $account->id, 'access_token' => 'still-valid-long-token']);
    Http::fake(['https://graph.threads.net/refresh_access_token*' => Http::response($body, 200)]);

    expect(fn () => app(TokenManager::class)->fresh($account->fresh(), force: true))
        ->toThrow(TransientTokenRefreshException::class, 'Threads token refresh failed: HTTP 200 without an access token');

    $account->refresh();
    expect($account->secret->access_token)->toBe('still-valid-long-token')
        ->and($account->status)->toBe(ConnectedAccountStatus::Active)
        ->and($account->token_expires_at->equalTo($expiresAt))->toBeTrue()
        ->and($account->last_refreshed_at)->toBeNull()
        ->and($account->refresh_failed_at)->toBeNull();
})->with([
    'not JSON' => ['<html>Service is busy</html>'],
    'JSON without a token' => [['expires_in' => 5183944]],
    'an empty token' => [['access_token' => '', 'expires_in' => 5183944]],
    'a token that is not a string' => [['access_token' => ['nested'], 'expires_in' => 5183944]],
]);

test('a threads exchange that answers 200 without a token fails the connection', function () {
    Http::fake(['https://graph.threads.net/access_token*' => Http::response('<html>Service is busy</html>', 200)]);

    expect(fn () => app(ThreadsTokenExchanger::class)->exchangeForLongLived('short-token'))
        ->toThrow(TokenRefreshException::class, 'Threads long-lived token exchange failed: HTTP 200 without an access token');
});

test('an oauth refresh that answers 200 without a token keeps the old tokens and is retried', function (Platform $platform, string $endpoint, mixed $body) {
    $expiresAt = now()->addHour()->startOfSecond();
    $account = ConnectedAccount::factory()->create(['platform' => $platform->value, 'token_expires_at' => $expiresAt]);
    ConnectedAccountSecret::factory()->create([
        'connected_account_id' => $account->id,
        'access_token' => 'still-valid-access',
        'refresh_token' => 'current-refresh',
    ]);
    Http::fake([$endpoint => Http::response($body, 200)]);

    expect(fn () => app(TokenManager::class)->fresh($account->fresh(), force: true))
        ->toThrow(TransientTokenRefreshException::class);

    $account->refresh();
    expect($account->secret->access_token)->toBe('still-valid-access')
        ->and($account->secret->refresh_token)->toBe('current-refresh')
        ->and($account->status)->toBe(ConnectedAccountStatus::Active)
        ->and($account->token_expires_at->equalTo($expiresAt))->toBeTrue()
        ->and($account->last_refreshed_at)->toBeNull();
})->with([
    'x' => [Platform::X, 'https://api.twitter.com/2/oauth2/token'],
    'linkedin' => [Platform::LinkedIn, 'https://www.linkedin.com/oauth/v2/accessToken'],
])->with([
    'not JSON' => ['<html>Service is busy</html>'],
    'JSON without a token' => [['expires_in' => 7200]],
]);

test('a bluesky oauth refresh that answers 200 without a token keeps the old tokens and is retried', function (mixed $body) {
    $expiresAt = now()->addHour()->startOfSecond();
    $account = ConnectedAccount::factory()->create([
        'platform' => Platform::Bluesky->value,
        'auth_method' => 'oauth',
        'token_expires_at' => $expiresAt,
    ]);
    ConnectedAccountSecret::factory()->create([
        'connected_account_id' => $account->id,
        'access_token' => 'still-valid-access',
        'refresh_token' => 'current-refresh',
        'session' => [
            'token_endpoint' => 'https://auth.bsky.test/oauth/token',
            'client_id' => 'http://localhost/?redirect_uri=http%3A%2F%2F127.0.0.1%2Fcallback',
            'dpop_private_jwk' => app(DPoP::class)->generateKey(),
        ],
    ]);
    Http::fake(['https://auth.bsky.test/oauth/token' => Http::response($body, 200)]);

    expect(fn () => app(TokenManager::class)->fresh($account->fresh(), force: true))
        ->toThrow(TransientTokenRefreshException::class);

    $account->refresh();
    expect($account->secret->access_token)->toBe('still-valid-access')
        ->and($account->secret->refresh_token)->toBe('current-refresh')
        ->and($account->status)->toBe(ConnectedAccountStatus::Active)
        ->and($account->token_expires_at->equalTo($expiresAt))->toBeTrue()
        ->and($account->last_refreshed_at)->toBeNull();
    Http::assertSentCount(1);
})->with([
    'not JSON' => ['<html>Service is busy</html>'],
    'JSON without a token' => [['expires_in' => 3600]],
]);
