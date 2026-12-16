<?php

declare(strict_types=1);

namespace App\Services\ConnectedAccounts;

use App\Dto\ConnectedAccount\ConnectedAccountData;
use App\Enums\Platform;
use App\Services\Atproto\AtprotoHttp;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use RuntimeException;
use Throwable;

class BlueskyConnector
{
    private const string DEFAULT_PDS = 'https://bsky.social';

    private const string APPVIEW = 'https://public.api.bsky.app';

    private readonly AtprotoHttp $atproto;

    public function __construct(private readonly HttpFactory $http, ?AtprotoHttp $atproto = null)
    {
        $this->atproto = $atproto ?? app(AtprotoHttp::class);
    }

    public function connect(string $identifier, string $appPassword, ?string $pdsUrl = null): ConnectedAccountData
    {
        $identifier = $this->normalizeIdentifier($identifier);
        $pds = $this->resolvePds($identifier, $pdsUrl);

        // AtprotoHttp guards the resolved endpoint too (not just a user override)
        // before credentials go to it: the DID-document endpoint is attacker-influenceable.
        $sessionResponse = $this->atproto->to($pds)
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

        $profileResponse = $this->atproto->get(
            $pds.'/xrpc/app.bsky.actor.getProfile',
            ['actor' => $did],
            fn (PendingRequest $request, bool $onPds): PendingRequest => ($onPds ? $request->withToken((string) $session['accessJwt']) : $request)
                ->timeout(10)
                ->connectTimeout(5)
                ->acceptJson(),
        );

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
        $this->atproto->assertAllowed($url);
    }

    private function resolveHandleToDid(string $handle): ?string
    {
        $response = $this->http->timeout(5)->connectTimeout(3)->acceptJson()
            ->get(self::APPVIEW.'/xrpc/com.atproto.identity.resolveHandle', ['handle' => $handle]);
        $did = $this->didFrom($response);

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
                $response = $this->atproto->get(
                    $service.'/xrpc/com.atproto.identity.resolveHandle',
                    ['handle' => $handle],
                    fn (PendingRequest $request): PendingRequest => $request->timeout(5)->connectTimeout(3)->acceptJson(),
                );
            } catch (RuntimeException) {
                // A refused host or redirect hop: try the next candidate.
                continue;
            }

            $did = $this->didFrom($response);

            if ($did !== null) {
                return $did;
            }
        }

        return null;
    }

    private function didFrom(Response $response): ?string
    {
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
