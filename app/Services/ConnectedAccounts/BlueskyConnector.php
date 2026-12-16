<?php

declare(strict_types=1);

namespace App\Services\ConnectedAccounts;

use App\Dto\ConnectedAccount\ConnectedAccountData;
use App\Enums\Platform;
use App\Support\Concerns\PinsCurlResolution;
use App\Support\PublicUrlGuard;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\PendingRequest;
use RuntimeException;
use Throwable;

class BlueskyConnector
{
    use PinsCurlResolution;

    private const string DEFAULT_PDS = 'https://bsky.social';

    private const string APPVIEW = 'https://public.api.bsky.app';

    private readonly PublicUrlGuard $guard;

    public function __construct(private readonly HttpFactory $http, ?PublicUrlGuard $guard = null)
    {
        $this->guard = $guard ?? app(PublicUrlGuard::class);
    }

    public function connect(string $identifier, string $appPassword, ?string $pdsUrl = null): ConnectedAccountData
    {
        $identifier = $this->normalizeIdentifier($identifier);
        $pds = $this->resolvePds($identifier, $pdsUrl);

        // serviceRequest() guards the resolved endpoint too (not just a user override)
        // before credentials go to it: the DID-document endpoint is attacker-influenceable.
        $sessionResponse = $this->serviceRequest($pds)
            ->timeout(10)
            ->connectTimeout(5)
            ->acceptJson()
            ->post($pds.'/xrpc/com.atproto.server.createSession', [
                'identifier' => $identifier,
                'password' => $appPassword,
            ]);

        if ($sessionResponse->failed()) {
            throw new RuntimeException('Bluesky rejected those credentials. Check the identifier and app password.');
        }

        $session = $sessionResponse->json();
        $did = (string) ($session['did'] ?? '');

        if ($did === '') {
            throw new RuntimeException('Bluesky did not return an account identity.');
        }

        $profileResponse = $this->serviceRequest($pds)
            ->timeout(10)
            ->connectTimeout(5)
            ->withToken((string) $session['accessJwt'])
            ->acceptJson()
            ->get($pds.'/xrpc/app.bsky.actor.getProfile', ['actor' => $did]);

        /** @var array<string, mixed> $profile */
        $profile = $profileResponse->successful() ? (array) $profileResponse->json() : [];

        $handle = $profile['handle'] ?? $session['handle'] ?? $did;

        return new ConnectedAccountData(
            platform: Platform::Bluesky,
            remoteAccountId: $did,
            handle: '@'.$handle,
            displayName: $profile['displayName'] ?? null,
            avatarUrl: $profile['avatar'] ?? null,
            authMethod: 'app_password',
            appPassword: $appPassword,
            session: [
                'accessJwt' => $session['accessJwt'] ?? null,
                'refreshJwt' => $session['refreshJwt'] ?? null,
                'pds' => $pds,
            ],
        );
    }

    public function resolveDid(string $identifier): ?string
    {
        $identifier = $this->normalizeIdentifier($identifier);

        if (str_starts_with($identifier, 'did:')) {
            return $identifier;
        }

        return $this->resolveHandleToDid($identifier);
    }

    public function resolvePds(string $identifier, ?string $override): string
    {
        $did = null;

        return $this->resolvePdsAndDid($identifier, $override, $did);
    }

    public function resolvePdsAndDid(string $identifier, ?string $override, ?string &$did): string
    {
        $identifier = $this->normalizeIdentifier($identifier);

        if ($override !== null && trim($override) !== '') {
            $pds = rtrim(trim($override), '/');
            $this->assertSafeServiceUrl($pds);

            try {
                $did = $this->resolveDid($identifier);
            } catch (Throwable) {
                // DID resolution is best-effort when a PDS override is provided.
            }

            return $pds;
        }

        try {
            $did = $this->resolveHandleToDid($identifier);
            $pds = $did ? $this->resolveDidToPds($did) : null;

            return $pds ?? self::DEFAULT_PDS;
        } catch (Throwable) {
            return self::DEFAULT_PDS;
        }
    }

    /**
     * Reject service endpoints that could turn this server into an SSRF proxy:
     * only https is allowed, and the host must resolve to public addresses only.
     *
     * @throws RuntimeException when the endpoint is not a safe public https URL
     */
    public function assertSafeServiceUrl(string $url): void
    {
        $this->serviceAddresses($url);
    }

    /**
     * A request to a service whose host the user influences (a PDS, a handle's
     * domain, an authorization server). The host is resolved and checked, and the
     * connection is pinned to the checked address, so a rebinding DNS answer, an
     * environment proxy or a redirect cannot reach an internal address.
     *
     * @throws RuntimeException when the endpoint is not a safe public https URL
     */
    public function serviceRequest(string $url): PendingRequest
    {
        ['host' => $host, 'ips' => $ips] = $this->serviceAddresses($url);

        return $this->http->withOptions([
            'allow_redirects' => false,
            'proxy' => '',
            'decode_content' => false,
            'curl' => $this->pinnedResolution($host, 'https', $url, $ips),
        ]);
    }

    /**
     * @return array{host: string, ips: non-empty-list<string>}
     *
     * @throws RuntimeException
     */
    private function serviceAddresses(string $url): array
    {
        if (parse_url($url, PHP_URL_SCHEME) !== 'https') {
            throw new RuntimeException('The Bluesky service URL must use https.');
        }

        $host = parse_url($url, PHP_URL_HOST);

        if (! is_string($host) || $host === '' || parse_url($url, PHP_URL_USER) !== null) {
            throw new RuntimeException('That Bluesky service URL is not allowed.');
        }

        $host = strtolower(trim($host, '[]'));

        return ['host' => $host, 'ips' => $this->guard->addresses($host)];
    }

    private function resolveHandleToDid(string $handle): ?string
    {
        $did = $this->resolveHandleAt($this->http->acceptJson(), self::APPVIEW, $handle);

        if ($did !== null) {
            return $did;
        }

        $candidates = [];
        $parts = explode('.', $handle);
        if (count($parts) > 2) {
            $candidates[] = 'https://'.implode('.', array_slice($parts, 1));
        }
        $candidates[] = 'https://'.$handle;

        foreach ($candidates as $service) {
            try {
                $request = $this->serviceRequest($service);
            } catch (RuntimeException) {
                continue;
            }

            $did = $this->resolveHandleAt($request, $service, $handle);

            if ($did !== null) {
                return $did;
            }
        }

        return null;
    }

    private function resolveHandleAt(PendingRequest $request, string $service, string $handle): ?string
    {
        $response = $request
            ->timeout(5)
            ->connectTimeout(3)
            ->acceptJson()
            ->get($service.'/xrpc/com.atproto.identity.resolveHandle', ['handle' => $handle]);

        $did = $response->successful() ? $response->json('did') : null;

        return is_string($did) && str_starts_with($did, 'did:') ? $did : null;
    }

    private function normalizeIdentifier(string $identifier): string
    {
        return ltrim(trim($identifier), '@');
    }

    public function resolveDidToPds(string $did): ?string
    {
        $response = $this->http
            ->timeout(10)
            ->connectTimeout(5)
            ->acceptJson()
            ->get('https://plc.directory/'.$did);

        if ($response->failed()) {
            return null;
        }

        /** @var array<int, array{type?: string, serviceEndpoint?: string}> $services */
        $services = $response->json('service', []);

        foreach ($services as $service) {
            if (($service['type'] ?? null) === 'AtprotoPersonalDataServer' && isset($service['serviceEndpoint'])) {
                return rtrim((string) $service['serviceEndpoint'], '/');
            }
        }

        return null;
    }
}
