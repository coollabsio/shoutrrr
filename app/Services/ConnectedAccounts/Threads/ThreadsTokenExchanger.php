<?php

declare(strict_types=1);

namespace App\Services\ConnectedAccounts\Threads;

use App\Exceptions\TokenRefreshException;
use App\Exceptions\TransientTokenRefreshException;
use App\Support\TokenEndpointError;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Date;
use SensitiveParameter;

class ThreadsTokenExchanger
{
    private const string BASE_URL = 'https://graph.threads.net';

    public function __construct(private readonly HttpFactory $http) {}

    /**
     * Exchange the short-lived (~1h) token Socialite hands back from the code
     * exchange for a long-lived (~60d) one. Must happen immediately after the
     * OAuth callback, before the account is persisted.
     *
     * @return array{token: string, expiresAt: CarbonImmutable}
     */
    public function exchangeForLongLived(#[SensitiveParameter] string $shortToken): array
    {
        $response = $this->http->get(self::BASE_URL.'/access_token', [
            'grant_type' => 'th_exchange_token',
            'client_secret' => config('services.threads.client_secret'),
            'access_token' => $shortToken,
        ]);

        if ($response->failed()) {
            throw new TokenRefreshException('Threads long-lived token exchange failed: '.$this->errorDetail($response, $shortToken));
        }

        return $this->tokenPayload($response);
    }

    /**
     * Refresh a long-lived Threads token before it lapses. The token must be
     * at least 24h old and not yet expired; Threads has no separate refresh
     * token — the long-lived access token refreshes itself.
     *
     * @return array{token: string, expiresAt: CarbonImmutable}
     */
    public function refresh(#[SensitiveParameter] string $longToken): array
    {
        try {
            $response = $this->http->get(self::BASE_URL.'/refresh_access_token', [
                'grant_type' => 'th_refresh_token',
                'access_token' => $longToken,
            ]);
        } catch (ConnectionException $exception) {
            throw new TransientTokenRefreshException('Threads token refresh failed: '.$exception->getMessage(), previous: $exception);
        }

        if ($response->failed()) {
            $message = 'Threads token refresh failed: '.$this->errorDetail($response, $longToken);

            if ($response->status() === 429 || $response->status() >= 500) {
                throw new TransientTokenRefreshException($message);
            }

            throw new TokenRefreshException($message);
        }

        return $this->tokenPayload($response);
    }

    /**
     * Surface the status and the Graph API's own error text in the exception so
     * token failures are debuggable in production. The text is shown to users and
     * sent to webhooks, and Meta can quote the token it refused.
     */
    private function errorDetail(Response $response, #[SensitiveParameter] string $token): string
    {
        $message = TokenEndpointError::message($response);

        return "HTTP {$response->status()}".($message === null ? '' : ': '.str_replace($token, '[token]', $message));
    }

    /**
     * @return array{token: string, expiresAt: CarbonImmutable}
     */
    private function tokenPayload(Response $response): array
    {
        return [
            'token' => (string) $response->json('access_token'),
            'expiresAt' => Date::now()->addSeconds((int) $response->json('expires_in'))->toImmutable(),
        ];
    }
}
