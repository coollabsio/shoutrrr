<?php

declare(strict_types=1);

namespace App\Services\Publishing;

use App\Enums\ConnectedAccountStatus;
use App\Enums\Platform;
use App\Enums\UsageCategory;
use App\Exceptions\TokenRefreshException;
use App\Exceptions\TransientTokenRefreshException;
use App\Models\ConnectedAccount;
use App\Models\ConnectedAccountSecret;
use App\Services\Atproto\AtprotoHttp;
use App\Services\Atproto\DPoP;
use App\Services\ConnectedAccounts\Threads\ThreadsTokenExchanger;
use App\Services\ConnectedAccounts\TikTok\TikTokTokenClient;
use App\Services\Usage\Concerns\TracksUsage;
use App\Support\RefusedHostException;
use App\Support\TokenEndpointError;
use App\Support\UnresolvableHostException;
use App\Support\UsageOperation;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use Throwable;

class TokenManager
{
    use TracksUsage;

    private const int SKEW_SECONDS = 120;

    /**
     * Lease held while refreshing a single account. Single-use refresh tokens
     * (X, Bluesky) rotate on every call, so a refresh that loses the lock
     * mid-flight lets a second worker rotate concurrently and replay the
     * consumed token. The lease must comfortably exceed one refresh — two token
     * requests (the request plus the DPoP-nonce retry) at REFRESH_TIMEOUT_SECONDS
     * each, plus metering and DB writes under load — so it never expires while a
     * holder is still working.
     */
    private const int REFRESH_LOCK_SECONDS = 120;

    /**
     * Token-request timeout. A client-side timeout is the worst refresh outcome:
     * the server may already have rotated the single-use refresh token, so we keep
     * the consumed one and the next refresh is rejected as a replay (atproto then
     * revokes the whole session). The atproto auth server fetches our client
     * metadata and JWKS during the refresh, so give it ample time to answer.
     */
    private const int REFRESH_TIMEOUT_SECONDS = 30;

    // Skip a Bluesky refresh if we rotated the single-use token within this window.
    // Keeps a burst of pollers from each rotating again; 600s ≪ the accessJwt life.
    private const int BLUESKY_REFRESH_MIN_INTERVAL_SECONDS = 600;

    private const string BLUESKY_DEFAULT_PDS = 'https://bsky.social';

    /**
     * How long a Bluesky server address must keep being refused before the
     * account is flipped to needs-attention.
     */
    private const int BLUESKY_REFUSAL_GRACE_SECONDS = 24 * 60 * 60;

    public function __construct(
        private readonly HttpFactory $http,
        private readonly DPoP $dpop,
        private readonly ThreadsTokenExchanger $threadsExchanger,
        private readonly TikTokTokenClient $tikTokTokens,
        private readonly AtprotoHttp $atproto,
    ) {}

    /**
     * Resolve usable credentials for an account, refreshing the OAuth token when it
     * is expired/near-expiry. The proactive sweeper passes `force: true` to refresh
     * every account inside its (wider) window, ahead of the just-in-time skew band.
     *
     * @return array<string, mixed>
     */
    public function fresh(ConnectedAccount $account, bool $force = false, ?string $rejectedAccessToken = null): array
    {
        $secret = $account->secret()->firstOrFail();

        if ($account->platform === Platform::Bluesky) {
            $this->assertBlueskyServersAllowed($account, $secret);
        }

        if ($account->platform === Platform::Bluesky && $account->auth_method === 'app_password') {
            return $this->blueskyCredentials($account, $force);
        }

        if ($account->platform === Platform::Bluesky && $account->auth_method === 'oauth') {
            return $this->blueskyOAuthCredentials($account, $secret, $force, $rejectedAccessToken);
        }

        if ($account->platform === Platform::Threads) {
            return $this->threadsCredentials($account, $secret, $force);
        }

        if ($account->platform === Platform::TikTok) {
            return $this->tikTokCredentials($account, $secret, $force, $rejectedAccessToken);
        }

        // Facebook/Instagram authenticate with a Page access token minted from a
        // long-lived user token, which does not expire (stored with a null
        // `token_expires_at`). They have no OAuth refresh token, so they must not
        // fall through to the generic refresh path below — that treats null
        // expiry as "needs refresh" and would POST an empty refresh_token to the
        // LinkedIn token endpoint, 400 the request, and flip the account to
        // needs-attention. Hand back the stored Page token directly.
        if ($account->platform === Platform::Facebook || $account->platform === Platform::Instagram) {
            return ['access_token' => $secret->access_token];
        }

        // Discord authenticates with the webhook URL itself (stored in access_token),
        // which never expires and has no OAuth refresh. Hand it back directly so it
        // does not fall into the generic refresh path (null expiry => "needs refresh").
        if ($account->platform === Platform::Discord) {
            return ['webhook_url' => $secret->access_token];
        }

        if (! $force && ! $this->needsRefresh($account)) {
            return ['access_token' => $secret->access_token];
        }

        return Cache::lock("connected-account-token-refresh:{$account->id}", self::REFRESH_LOCK_SECONDS)
            ->block(10, function () use ($account, $force): array {
                $freshAccount = $account->newQueryWithoutScopes()->findOrFail($account->id);
                $freshSecret = $freshAccount->secret()->firstOrFail();

                if (! $force && ! $this->needsRefresh($freshAccount)) {
                    return ['access_token' => $freshSecret->access_token];
                }

                return $this->refreshOAuth($freshAccount, $freshSecret);
            });
    }

    /**
     * A Bluesky account's PDS and OAuth token endpoint come from data its holder
     * controls, and can start resolving to a refused address after connect. One
     * bad answer (a router that answers failed lookups with its own address, a
     * split-horizon flap) is treated as transient: the time of the first
     * refusal is kept on the account (server_refused_since) and the caller fails
     * quietly. Only when the refusal has lasted
     * BLUESKY_REFUSAL_GRACE_SECONDS is the account flipped to needs-attention,
     * so publishing, the pollers and the UI actions stop through their usual
     * TokenRefreshException handling. A check where every host passes forgets
     * the refusal. A host that does not resolve is left to fail as a connection
     * error.
     *
     * @throws TokenRefreshException
     */
    private function assertBlueskyServersAllowed(ConnectedAccount $account, ConnectedAccountSecret $secret): void
    {
        $session = $secret->session ?? [];
        $urls = [(string) ($session['pds'] ?? self::BLUESKY_DEFAULT_PDS)];

        if ($account->auth_method === 'oauth' && is_string($session['token_endpoint'] ?? null) && $session['token_endpoint'] !== '') {
            $urls[] = $session['token_endpoint'];
        }

        $allPassed = true;

        foreach ($urls as $url) {
            try {
                $this->atproto->assertAllowed($url);
            } catch (UnresolvableHostException) {
                $allPassed = false;
            } catch (RefusedHostException $exception) {
                $refusedSince = $this->recordServerRefusal($account);
                $context = [
                    ...$this->logContext($account),
                    'url' => $url,
                    'error' => $exception->getMessage(),
                    'refused_since' => $refusedSince->toIso8601String(),
                    'hint' => 'If this server is on a private network, the operator can set BLUESKY_ALLOW_PRIVATE_NETWORKS=true.',
                ];

                if ($refusedSince->gt(Date::now()->subSeconds(self::BLUESKY_REFUSAL_GRACE_SECONDS))) {
                    Log::info('Token refresh: bluesky server address refused; retrying until the refusal lasts a day', $context);

                    throw new TransientTokenRefreshException("Bluesky server address refused for account {$account->id}.", previous: $exception);
                }

                Log::warning('Token refresh: bluesky server address refused for a day; account needs attention', $context);

                $account->forceFill([
                    'status' => ConnectedAccountStatus::NeedsAttention->value,
                    'refresh_failed_at' => Date::now(),
                    'refresh_failure_reason' => "Your Bluesky server's address isn't reachable from this app. Reconnect, or ask the person who runs this app.",
                    'server_refused_since' => null,
                ])->save();

                throw new TokenRefreshException("Token refresh failed for account {$account->id}.", previous: $exception);
            }
        }

        if ($allPassed && $account->server_refused_since !== null) {
            $account->forceFill(['server_refused_since' => null])->save();
        }
    }

    /**
     * Record the first refusal of the account's server, unless one is already
     * stored (the in-memory model may be stale), and return when it started.
     */
    private function recordServerRefusal(ConnectedAccount $account): CarbonImmutable
    {
        $query = $account->newQueryWithoutScopes()->whereKey($account->getKey());
        (clone $query)->whereNull('server_refused_since')->update(['server_refused_since' => Date::now()]);

        $refusedSince = (clone $query)->firstOrFail()->server_refused_since ?? CarbonImmutable::now();
        $account->forceFill(['server_refused_since' => $refusedSince])->syncOriginalAttribute('server_refused_since');

        return $refusedSince;
    }

    private function needsRefresh(ConnectedAccount $account): bool
    {
        if ($account->token_expires_at === null) {
            return true;
        }

        return $account->token_expires_at->lte(Date::now()->addSeconds(self::SKEW_SECONDS));
    }

    private function refreshedRecently(ConnectedAccount $account): bool
    {
        return $account->last_refreshed_at !== null
            && $account->last_refreshed_at->gt(Date::now()->subSeconds(self::BLUESKY_REFRESH_MIN_INTERVAL_SECONDS));
    }

    /**
     * @return array<string, mixed>
     */
    private function blueskyOAuthCredentials(ConnectedAccount $account, ConnectedAccountSecret $secret, bool $force, ?string $rejectedAccessToken): array
    {
        if (! $force && ! $this->needsRefresh($account)) {
            return $this->blueskyOAuthPayload($secret);
        }

        $originalAccessToken = $rejectedAccessToken ?? $secret->access_token;

        try {
            return Cache::lock("connected-account-token-refresh:{$account->id}", self::REFRESH_LOCK_SECONDS)
                ->block(10, function () use ($account, $force, $originalAccessToken): array {
                    $freshAccount = $account->newQueryWithoutScopes()->findOrFail($account->id);
                    $freshSecret = $freshAccount->secret()->firstOrFail();

                    // A forced retry only rejects the token used by the failed request.
                    // Reuse a replacement obtained by another worker while we waited.
                    if (! $this->needsRefresh($freshAccount)
                        && (! $force || $freshSecret->access_token !== $originalAccessToken)) {
                        return $this->blueskyOAuthPayload($freshSecret);
                    }

                    return $this->refreshOAuth($freshAccount, $freshSecret);
                });
        } catch (LockTimeoutException $exception) {
            throw new TransientTokenRefreshException("Token refresh is busy for account {$account->id}.", previous: $exception);
        }
    }

    /**
     * Threads refresh does not fit the shared `refreshOAuth()` path: it's a GET
     * with `th_refresh_token`, no client credentials, and no separate refresh
     * token — the long-lived access token refreshes itself.
     *
     * @return array<string, mixed>
     */
    private function threadsCredentials(ConnectedAccount $account, ConnectedAccountSecret $secret, bool $force): array
    {
        if (! $force && ! $this->needsRefresh($account)) {
            return ['access_token' => $secret->access_token];
        }

        return Cache::lock("connected-account-token-refresh:{$account->id}", self::REFRESH_LOCK_SECONDS)
            ->block(10, function () use ($account, $force): array {
                $freshAccount = $account->newQueryWithoutScopes()->findOrFail($account->id);
                $freshSecret = $freshAccount->secret()->firstOrFail();

                if (! $force && ! $this->needsRefresh($freshAccount)) {
                    return ['access_token' => $freshSecret->access_token];
                }

                return $this->refreshThreads($freshAccount, $freshSecret);
            });
    }

    /**
     * @return array<string, mixed>
     */
    private function refreshThreads(ConnectedAccount $account, ConnectedAccountSecret $secret): array
    {
        try {
            $refreshed = $this->threadsExchanger->refresh((string) $secret->access_token);
        } catch (TransientTokenRefreshException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            $account->forceFill([
                'status' => ConnectedAccountStatus::NeedsAttention->value,
                'refresh_failed_at' => Date::now(),
                // Any other exception can quote the request, whose URL carries the token.
                'refresh_failure_reason' => $exception instanceof TokenRefreshException
                    ? $exception->getMessage()
                    : 'Threads token refresh failed.',
            ])->save();

            throw $exception;
        }

        $secret->forceFill(['access_token' => $refreshed['token']])->save();

        $account->forceFill([
            'token_expires_at' => $refreshed['expiresAt'],
            'last_refreshed_at' => Date::now(),
            'status' => ConnectedAccountStatus::Active->value,
            'refresh_failed_at' => null,
            'refresh_failure_reason' => null,
        ])->save();

        return ['access_token' => $refreshed['token']];
    }

    /**
     * TikTok refresh does not fit the shared `refreshOAuth()` path: the client
     * id is sent as `client_key` and failures arrive in the body, often with a
     * 200 status. Access tokens are short-lived and a refresh can rotate the
     * refresh token, so — like Bluesky — a forced retry only replaces the token
     * the failed request used and reuses one another worker minted meanwhile.
     *
     * @return array<string, mixed>
     */
    private function tikTokCredentials(ConnectedAccount $account, ConnectedAccountSecret $secret, bool $force, ?string $rejectedAccessToken): array
    {
        if (! $force && ! $this->needsRefresh($account)) {
            return ['access_token' => $secret->access_token];
        }

        $originalAccessToken = $rejectedAccessToken ?? $secret->access_token;

        try {
            return Cache::lock("connected-account-token-refresh:{$account->id}", self::REFRESH_LOCK_SECONDS)
                ->block(10, function () use ($account, $force, $originalAccessToken): array {
                    $freshAccount = $account->newQueryWithoutScopes()->findOrFail($account->id);
                    $freshSecret = $freshAccount->secret()->firstOrFail();

                    if (! $this->needsRefresh($freshAccount)
                        && (! $force || $freshSecret->access_token !== $originalAccessToken)) {
                        return ['access_token' => $freshSecret->access_token];
                    }

                    return $this->refreshTikTok($freshAccount, $freshSecret);
                });
        } catch (LockTimeoutException $exception) {
            throw new TransientTokenRefreshException("Token refresh is busy for account {$account->id}.", previous: $exception);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function refreshTikTok(ConnectedAccount $account, ConnectedAccountSecret $secret): array
    {
        try {
            $refreshed = $this->tikTokTokens->refresh($account, (string) $secret->refresh_token);
        } catch (TransientTokenRefreshException $exception) {
            throw $exception;
        } catch (TokenRefreshException $exception) {
            $account->forceFill([
                'status' => ConnectedAccountStatus::NeedsAttention->value,
                'refresh_failed_at' => Date::now(),
                'refresh_failure_reason' => $exception->getMessage(),
            ])->save();

            throw $exception;
        }

        $rotated = $refreshed['refresh_token'] !== $secret->refresh_token;

        // TikTok may have invalidated the old refresh token already: persist
        // the returned pair before anything else can interrupt this request.
        $secret->forceFill([
            'access_token' => $refreshed['access_token'],
            'refresh_token' => $refreshed['refresh_token'],
        ])->save();

        $account->forceFill([
            'token_expires_at' => $refreshed['expires_at'],
            'refresh_token_expires_at' => $refreshed['refresh_expires_at'] ?? $account->refresh_token_expires_at,
            // A new refresh token has a lifetime of its own, so a reminder to
            // reconnect before the old one ran out no longer applies.
            'reconnect_reminded_at' => $rotated ? null : $account->reconnect_reminded_at,
            'last_refreshed_at' => Date::now(),
            'status' => ConnectedAccountStatus::Active->value,
            'refresh_failed_at' => null,
            'refresh_failure_reason' => null,
        ])->save();

        return ['access_token' => $refreshed['access_token']];
    }

    /**
     * Hand the publisher a fresh Bluesky session. The accessJwt minted at connect
     * time expires ~2h later, so a draft scheduled or published any later fails
     * with "ExpiredToken". Mint a new accessJwt first: refresh with the long-lived
     * refreshJwt, then fall back to a full app-password login if that token has
     * also lapsed. Only when both fail do we surface the account as needing
     * attention and return the stale session (the publish then fails cleanly).
     *
     * `refreshSession` rotates the single-use refreshJwt on every call, so
     * concurrent callers — the publish, engagement, DM-poll, and repost jobs that
     * all call fresh() — would otherwise race: the winner rotates the token, the
     * loser POSTs the now-revoked one, 400s, falls back to createSession, and the
     * churn hammers Bluesky's login rate limit until the account flips to
     * needs-attention. ATProto's guidance is to serialize refreshes per session
     * (see the XRPC spec and bluesky-social/atproto#3637); do so per account and
     * re-read the rotated session under the lock. Tokens are opaque per spec, so we
     * gate the refresh on our own last_refreshed_at, not the accessJwt's expiry;
     * `force` (the publish's post-401 retry) skips that floor.
     *
     * @return array<string, mixed>
     */
    private function blueskyCredentials(ConnectedAccount $account, bool $force): array
    {
        if (! $force && $this->refreshedRecently($account)) {
            $secret = $account->secret()->firstOrFail();

            return ['session' => $secret->session ?? [], 'app_password' => $secret->app_password];
        }

        try {
            return Cache::lock("connected-account-token-refresh:{$account->id}", self::REFRESH_LOCK_SECONDS)
                ->block(10, function () use ($account, $force): array {
                    $freshAccount = $account->newQueryWithoutScopes()->findOrFail($account->id);
                    $freshSecret = $freshAccount->secret()->firstOrFail();

                    // Re-check under the lock: the winner rotated, so everyone else reuses it.
                    if (! $force && $this->refreshedRecently($freshAccount)) {
                        return ['session' => $freshSecret->session ?? [], 'app_password' => $freshSecret->app_password];
                    }

                    return $this->refreshBlueskyCredentials($freshAccount, $freshSecret);
                });
        } catch (LockTimeoutException) {
            // Another worker already holds the lock and is refreshing this session. Rather
            // than throw — which would fail the tries=1 publish job and risk flipping the
            // account to needs-attention — degrade to the concurrently-persisted session,
            // restoring the never-throw contract this path had before it was serialized.
            // The holder saves the rotated tokens before releasing, so the re-read is at
            // worst marginally stale and the publish proceeds with a valid session.
            $freshSecret = $account->secret()->firstOrFail();

            return ['session' => $freshSecret->session ?? [], 'app_password' => $freshSecret->app_password];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function refreshBlueskyCredentials(ConnectedAccount $account, ConnectedAccountSecret $secret): array
    {
        $session = $secret->session ?? [];
        $pds = (string) ($session['pds'] ?? self::BLUESKY_DEFAULT_PDS);

        try {
            $tokens = $this->refreshBlueskySession($pds, (string) ($session['refreshJwt'] ?? ''), $account)
                ?? $this->createBlueskySession($pds, (string) $account->remote_account_id, (string) $secret->app_password, $account);
        } catch (ConnectionException $exception) {
            Log::warning('Token refresh: connection failure', [...$this->logContext($account), 'error' => $exception->getMessage()]);

            throw new TransientTokenRefreshException("Token refresh failed for account {$account->id}.", previous: $exception);
        }

        if ($tokens === null) {
            Log::warning('Token refresh: bluesky session refresh and app-password login failed; account needs attention', $this->logContext($account));

            $account->forceFill([
                'status' => ConnectedAccountStatus::NeedsAttention->value,
                'refresh_failed_at' => Date::now(),
                'refresh_failure_reason' => 'Bluesky session refresh and app-password login failed.',
            ])->save();

            return ['session' => $session, 'app_password' => $secret->app_password];
        }

        $session = [...$session, ...$tokens, 'pds' => $pds];
        $secret->forceFill(['session' => $session])->save();

        Log::info('Token refresh: bluesky app-password session refreshed', $this->logContext($account));
        $account->forceFill([
            'last_refreshed_at' => Date::now(),
            'status' => ConnectedAccountStatus::Active->value,
            'refresh_failed_at' => null,
            'refresh_failure_reason' => null,
        ])->save();

        return ['session' => $session, 'app_password' => $secret->app_password];
    }

    /**
     * Exchange the refreshJwt for a new access/refresh pair. Returns null when the
     * refresh token is absent or rejected, so the caller can fall back to a login.
     *
     * @return array{accessJwt: string, refreshJwt: string}|null
     */
    private function refreshBlueskySession(string $pds, string $refreshJwt, ConnectedAccount $account): ?array
    {
        if ($refreshJwt === '') {
            return null;
        }

        // refreshSession authenticates with the refreshJwt as the bearer token.
        // Bound the request so a hung PDS cannot outlast the refresh lock's lease
        // (which would let a second worker refresh concurrently and race the
        // single-use refreshJwt); mirrors the timeouts used across the connectors.
        $response = $this->atproto->timeout(self::REFRESH_TIMEOUT_SECONDS)->connectTimeout(5)->withToken($refreshJwt)->acceptJson()
            ->post($pds.'/xrpc/com.atproto.server.refreshSession');

        $this->meter(UsageCategory::ExternalApi, UsageOperation::TOKEN_REFRESH, $account, $response);
        $this->logFailedResponse('Token refresh: bluesky refreshSession failed', $account, $response);

        if ($this->isTransientStatus($response->status())) {
            throw new TransientTokenRefreshException("Token refresh failed for account {$account->id}.");
        }

        return $this->blueskyTokens($response);
    }

    /**
     * Mint a brand-new session from the stored app password (which does not
     * expire). The DID is used as the login identifier.
     *
     * @return array{accessJwt: string, refreshJwt: string}|null
     */
    private function createBlueskySession(string $pds, string $identifier, string $appPassword, ConnectedAccount $account): ?array
    {
        if ($identifier === '' || $appPassword === '') {
            return null;
        }

        $response = $this->atproto->timeout(self::REFRESH_TIMEOUT_SECONDS)->connectTimeout(5)->acceptJson()
            ->post($pds.'/xrpc/com.atproto.server.createSession', [
                'identifier' => $identifier,
                'password' => $appPassword,
            ]);

        $this->meter(UsageCategory::ExternalApi, UsageOperation::TOKEN_REFRESH, $account, $response);
        $this->logFailedResponse('Token refresh: bluesky createSession failed', $account, $response);

        if ($this->isTransientStatus($response->status())) {
            throw new TransientTokenRefreshException("Token refresh failed for account {$account->id}.");
        }

        return $this->blueskyTokens($response);
    }

    /**
     * @return array{accessJwt: string, refreshJwt: string}|null
     */
    private function blueskyTokens(Response $response): ?array
    {
        if ($response->failed()) {
            return null;
        }

        $accessJwt = (string) $response->json('accessJwt');
        $refreshJwt = (string) $response->json('refreshJwt');

        if ($accessJwt === '' || $refreshJwt === '') {
            return null;
        }

        return ['accessJwt' => $accessJwt, 'refreshJwt' => $refreshJwt];
    }

    /**
     * @return array<string, mixed>
     */
    private function refreshOAuth(ConnectedAccount $account, ConnectedAccountSecret $secret): array
    {
        if ($account->platform === Platform::Bluesky) {
            $endpoint = (string) ($secret->session['token_endpoint'] ?? '');
            $issuer = (string) ($secret->session['issuer'] ?? $secret->session['auth_server'] ?? $endpoint);
        } elseif ($account->platform === Platform::X) {
            $endpoint = 'https://api.twitter.com/2/oauth2/token';
        } else {
            $endpoint = 'https://www.linkedin.com/oauth/v2/accessToken';
        }

        // LinkedIn Pages/organizations are minted by — and so must be refreshed
        // against — the dedicated Community Management app, not the personal one.
        $configKey = $account->isLinkedInOrganization()
            ? 'services.linkedin-pages'
            : $account->platform->configKey();
        $clientId = $account->platform === Platform::Bluesky
            ? (string) ($secret->session['client_id'] ?? route('oauth.bluesky.metadata'))
            : (string) config($configKey.'.client_id');
        $clientSecret = (string) config($configKey.'.client_secret');

        // Bound the token request so a hung endpoint cannot outlast the refresh
        // lock's lease and let a second worker race the single-use refresh token.
        // A Bluesky token endpoint comes from OAuth metadata the account's PDS points at.
        $client = $account->platform === Platform::Bluesky ? $this->atproto : $this->http;
        $request = $client->asForm()->timeout(self::REFRESH_TIMEOUT_SECONDS)->connectTimeout(5);

        $body = [
            'grant_type' => 'refresh_token',
            'refresh_token' => (string) $secret->refresh_token,
            'client_id' => $clientId,
        ];

        // X is a confidential client (it has a client secret), so its token endpoint
        // requires the credentials via HTTP Basic auth — sending them in the body 401s
        // with "Missing valid authorization header". LinkedIn expects them in the body.
        if ($account->platform === Platform::X) {
            $request = $request->withBasicAuth($clientId, $clientSecret);
        } elseif ($account->platform === Platform::Bluesky) {
            /** @var array{kty: string, crv: string, x: string, y: string, d: string}|null $key */
            $key = $secret->session['dpop_private_jwk'] ?? null;
            if ($key === null || $endpoint === '') {
                Log::error('Token refresh: bluesky oauth session is missing its DPoP key or token endpoint', $this->logContext($account));

                throw new TokenRefreshException("Token refresh failed for account {$account->id}.");
            }
            // Confidential clients authenticate every token request — including refresh
            // (atproto OAuth spec: refresh must reuse the connect-time auth method) —
            // with a private_key_jwt assertion; the loopback dev client (the synthesized
            // `http://localhost/?…` id) is public and must not send one. Derive this from
            // the stored client_id, NOT by re-deriving route('oauth.bluesky.metadata')
            // here: refreshOAuth runs in queue workers, where route() takes its scheme/
            // host from APP_URL and drifts from the web-request context that connected the
            // account (e.g. behind a reverse proxy). A mismatch dropped the assertion, so
            // the auth server rejected the refresh with invalid_client and the account was
            // flipped to needs-attention.
            $usesAssertion = ! str_starts_with($clientId, 'http://localhost');
            if ($usesAssertion) {
                $body['client_assertion_type'] = 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer';
                $body['client_assertion'] = $this->dpop->clientAssertion($issuer, $this->dpop->signingKey(), $clientId);
            }
            $request = $request->withHeader('DPoP', $this->dpop->proof('POST', $endpoint, $key, nonce: $secret->session['dpop_nonce'] ?? null));
        } else {
            $body['client_secret'] = $clientSecret;
        }

        try {
            $response = $request->post((string) $endpoint, $body);

            // Retry ONLY the DPoP nonce handshake: atproto answers the first token
            // request with 400 use_dpop_nonce and a server nonce, and does NOT consume
            // the refresh token on that response, so re-POSTing it is safe. Retrying on
            // any other failure would risk re-submitting a single-use token the server
            // may already have rotated, producing a "Refresh token replayed" error.
            if ($response->failed() && $account->platform === Platform::Bluesky
                && $response->json('error') === 'use_dpop_nonce') {
                $nonce = $response->header('DPoP-Nonce');
                if ($nonce !== '') {
                    if ($usesAssertion) {
                        $body['client_assertion'] = $this->dpop->clientAssertion($issuer, $this->dpop->signingKey(), $clientId);
                    }
                    $response = $this->atproto->asForm()->timeout(self::REFRESH_TIMEOUT_SECONDS)->connectTimeout(5)
                        ->withHeader('DPoP', $this->dpop->proof('POST', $endpoint, $key, nonce: $nonce))
                        ->post((string) $endpoint, $body);
                }
            }
        } catch (ConnectionException $exception) {
            // The server may have rotated the refresh token before we gave up; if so
            // the next refresh is rejected as a replay. Log it so that is traceable.
            Log::warning('Token refresh: connection failure or timeout; refresh token may have been rotated server-side', [
                ...$this->logContext($account),
                'error' => $exception->getMessage(),
            ]);

            // A timeout/connection failure is a transient provider issue, not a bad
            // token. Leave the account Active so the next sweep retries, and signal the
            // caller to back off rather than flip it to needs-attention or report an
            // error. (Uncaught, this would also abort the sweep's whole each() loop.)
            throw new TransientTokenRefreshException("Token refresh failed for account {$account->id}.", previous: $exception);
        }

        if ($response->failed()) {
            $this->meter(UsageCategory::ExternalApi, UsageOperation::TOKEN_REFRESH, $account, $response);
            $this->logFailedResponse('Token refresh: oauth refresh rejected', $account, $response);

            if ($this->isTransientStatus($response->status())) {
                // Provider hiccup (429/5xx). The stored token is still valid — the sweep
                // refreshes up to 6h ahead of expiry — so keep the account Active and let
                // the next attempt retry instead of flipping it to needs-attention and
                // spamming Sentry for a failure that self-heals.
                throw new TransientTokenRefreshException("Token refresh failed for account {$account->id}.");
            }

            $account->forceFill([
                'status' => ConnectedAccountStatus::NeedsAttention->value,
                'refresh_failed_at' => Date::now(),
                'refresh_failure_reason' => $this->refreshFailureReason($response),
            ])->save();

            throw new TokenRefreshException("Token refresh failed for account {$account->id}.");
        }

        $accessToken = $response->json('access_token');

        if (! is_string($accessToken) || $accessToken === '') {
            // A success without a token (a proxy's page, a truncated body) is no answer at all.
            // Keep the stored tokens and leave the account Active so the next attempt retries.
            $this->meter(UsageCategory::ExternalApi, UsageOperation::TOKEN_REFRESH, $account, $response);
            Log::warning('Token refresh: oauth refresh answered without an access token', [
                ...$this->logContext($account),
                'status' => $response->status(),
            ]);

            throw new TransientTokenRefreshException("Token refresh failed for account {$account->id}.");
        }

        $refreshToken = $response->json('refresh_token') ?? $secret->refresh_token;
        $expiresIn = (int) ($response->json('expires_in') ?? 0);

        // The auth server has now consumed and rotated the single-use refresh token.
        // Persist the rotated token FIRST — before metering or the status update — so an
        // interruption in this window (deploy/SIGTERM, OOM, worker timeout) cannot strand
        // the new token and force the next refresh to POST the consumed one, which the
        // server rejects with "Refresh token replayed".
        $secret->forceFill([
            'access_token' => $accessToken,
            'refresh_token' => $refreshToken,
            'session' => $account->platform === Platform::Bluesky
                ? [...($secret->session ?? []), 'dpop_nonce' => $response->header('DPoP-Nonce')]
                : $secret->session,
        ])->save();

        $account->forceFill([
            'token_expires_at' => $expiresIn > 0 ? Date::now()->addSeconds($expiresIn) : null,
            'last_refreshed_at' => Date::now(),
            'status' => ConnectedAccountStatus::Active->value,
            'refresh_failed_at' => null,
            'refresh_failure_reason' => null,
        ])->save();

        $this->meter(UsageCategory::ExternalApi, UsageOperation::TOKEN_REFRESH, $account, $response);

        Log::info('Token refresh: oauth token refreshed', [
            ...$this->logContext($account),
            'expires_in' => $expiresIn,
            'refresh_token_rotated' => $response->json('refresh_token') !== null,
        ]);

        return $account->platform === Platform::Bluesky
            ? $this->blueskyOAuthPayload($secret->refresh())
            : ['access_token' => $accessToken];
    }

    /**
     * @return array<string, mixed>
     */
    private function blueskyOAuthPayload(ConnectedAccountSecret $secret): array
    {
        $session = $secret->session ?? [];

        return [
            'access_token' => $secret->access_token,
            'session' => [
                ...$session,
                'accessJwt' => $secret->access_token,
            ],
        ];
    }

    /**
     * A refresh failure is transient — worth retrying without flipping the account —
     * when the token endpoint rate-limits (429) or returns a server error (5xx).
     * Auth failures (400 invalid_grant, 401 invalid_client, 403) are permanent and
     * require the user to reconnect. Mirrors the connectors' MapsHttpErrors trait.
     */
    private function isTransientStatus(int $status): bool
    {
        return $status === 429 || $status >= 500;
    }

    /**
     * @return array{account_id: string, platform: string, auth_method: string|null}
     */
    private function logContext(ConnectedAccount $account): array
    {
        return [
            'account_id' => (string) $account->id,
            'platform' => $account->platform->value,
            'auth_method' => $account->auth_method,
        ];
    }

    /**
     * Log a failed token-endpoint response. An error body carries the provider's
     * error code (e.g. "invalid_grant: Refresh token replayed"), never a token, so
     * an excerpt is safe to keep for later debugging.
     */
    private function logFailedResponse(string $message, ConnectedAccount $account, Response $response): void
    {
        if (! $response->failed()) {
            return;
        }

        Log::warning($message, [
            ...$this->logContext($account),
            'status' => $response->status(),
            'error' => $response->json('error'),
            'error_description' => $response->json('error_description') ?? $response->json('message'),
            'body' => mb_substr($response->body(), 0, 500),
        ]);
    }

    private function refreshFailureReason(Response $response): string
    {
        return "HTTP {$response->status()}: ".(TokenEndpointError::message($response) ?? 'OAuth token refresh failed.');
    }
}
