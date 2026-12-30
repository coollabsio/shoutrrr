<?php

declare(strict_types=1);

namespace App\Services\Auth\Socialite;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Socialite\Two\AbstractProvider;
use Laravel\Socialite\Two\User;
use RuntimeException;

/**
 * Socialite driver for any OpenID Connect provider (Authentik, Keycloak,
 * Authelia, Pocket ID, …), used for social login only.
 *
 * Endpoints come from the issuer's discovery document, so the issuer URL and
 * client credentials are the only settings. It runs the authorization code flow
 * with PKCE and reads the profile from the userinfo endpoint, as the Google and
 * LinkedIn drivers do. The ID token is never read, so there is no signature to
 * verify: the profile comes straight from the provider over the back channel.
 */
class OidcProvider extends AbstractProvider
{
    private const int TIMEOUT_SECONDS = 10;

    private const int DISCOVERY_CACHE_SECONDS = 3600;

    protected $scopeSeparator = ' ';

    /** @var array<int, string> */
    protected $scopes = ['openid', 'profile', 'email'];

    protected $usesPKCE = true;

    private string $issuer = '';

    public function setIssuer(string $issuer): static
    {
        $this->issuer = mb_rtrim(mb_trim($issuer), '/');

        return $this;
    }

    protected function getAuthUrl($state): string
    {
        $endpoint = $this->endpoint('authorization_endpoint');
        $query = http_build_query($this->getCodeFields($state), '', '&', $this->encodingType);

        // The spec lets an authorization endpoint carry its own query string.
        return $endpoint.(str_contains($endpoint, '?') ? '&' : '?').$query;
    }

    protected function getTokenUrl(): string
    {
        return $this->endpoint('token_endpoint');
    }

    /**
     * Uses Laravel's HTTP client so tests can exercise it with `Http::fake()`,
     * as ThreadsProvider does.
     *
     * @param  string  $code
     * @return array<string, mixed>
     */
    public function getAccessTokenResponse($code): array
    {
        $fields = $this->getTokenFields($code);
        $request = $this->http()->asForm();

        if (! $this->sendsSecretInBody()) {
            // RFC 6749 section 2.3.1: both parts are form-encoded before Basic encoding.
            $request->withBasicAuth(urlencode($this->clientId), urlencode($this->clientSecret));
            unset($fields['client_id'], $fields['client_secret']);
        }

        return (array) $request->post($this->getTokenUrl(), $fields)->throw()->json();
    }

    /**
     * @param  string  $token
     * @return array<string, mixed>
     */
    protected function getUserByToken($token): array
    {
        return (array) $this->http()
            ->withToken($token)
            ->get($this->endpoint('userinfo_endpoint'))
            ->throw()
            ->json();
    }

    /**
     * @param  array<string, mixed>  $user
     */
    protected function mapUserToObject(array $user): User
    {
        $subject = $user['sub'] ?? null;

        // `sub` is the only claim that identifies the user, so an empty one must
        // never be stored or matched.
        if (! is_string($subject) || $subject === '') {
            throw new RuntimeException('The OpenID Connect provider returned no subject.');
        }

        return (new User)->setRaw($user)->map([
            'id' => $subject,
            'nickname' => $user['preferred_username'] ?? $user['nickname'] ?? null,
            'name' => $user['name'] ?? null,
            'email' => $user['email'] ?? null,
            'avatar' => $user['picture'] ?? null,
        ]);
    }

    /**
     * Prefer the request body, Socialite's own default. Providers that omit the
     * list support only HTTP Basic, which is the default in the discovery spec.
     */
    private function sendsSecretInBody(): bool
    {
        return in_array(
            'client_secret_post',
            (array) ($this->discovery()['token_endpoint_auth_methods_supported'] ?? []),
            true,
        );
    }

    private function endpoint(string $key): string
    {
        $url = $this->discovery()[$key] ?? null;

        if (! is_string($url) || $url === '') {
            throw new RuntimeException("The OpenID Connect discovery document has no {$key}.");
        }

        return $url;
    }

    /**
     * @return array<string, mixed>
     */
    private function discovery(): array
    {
        if ($this->issuer === '') {
            throw new RuntimeException('OIDC_ISSUER_URL is not set.');
        }

        /** @var array<string, mixed> */
        return Cache::remember(
            'oidc-discovery:'.hash('sha256', $this->issuer),
            self::DISCOVERY_CACHE_SECONDS,
            function (): array {
                $document = (array) $this->http()
                    ->get($this->issuer.'/.well-known/openid-configuration')
                    ->throw()
                    ->json();

                $issuer = $document['issuer'] ?? null;

                // Trailing slashes are ignored: providers disagree on them, and
                // operators copy the URL either way.
                if (! is_string($issuer) || mb_rtrim($issuer, '/') !== $this->issuer) {
                    throw new RuntimeException('The OpenID Connect discovery document is for a different issuer.');
                }

                return $document;
            },
        );
    }

    private function http(): PendingRequest
    {
        return Http::acceptJson()->timeout(self::TIMEOUT_SECONDS);
    }
}
