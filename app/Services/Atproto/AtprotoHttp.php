<?php

declare(strict_types=1);

namespace App\Services\Atproto;

use App\Support\PublicUrlGuard;
use Closure;
use GuzzleHttp\Psr7\UriResolver;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use RuntimeException;

/**
 * HTTP for ATProto services whose host the account holder controls: a PDS named
 * by their DID document, their handle's domain, the authorization server their
 * PDS points at. Every URL must be https, its host is resolved and checked by
 * PublicUrlGuard, and the connection is pinned to the checked address, so a
 * rebinding DNS answer, an environment proxy or a redirect cannot reach an
 * internal address.
 */
class AtprotoHttp
{
    public const int MAX_REDIRECTS = 3;

    private const array REDIRECT_STATUSES = [301, 302, 303, 307, 308];

    public function __construct(
        private readonly HttpFactory $http,
        private readonly PublicUrlGuard $guard,
    ) {}

    /**
     * Refuse a URL these requests may not call.
     *
     * @throws RuntimeException with a message that is safe to show the user.
     */
    public function assertAllowed(string $url): void
    {
        $this->transport($url);
    }

    /**
     * A pinned request for $url that does not follow redirects.
     *
     * @throws RuntimeException when the URL is not a safe public https URL.
     */
    public function to(string $url): PendingRequest
    {
        return $this->http->withOptions($this->transport($url));
    }

    /**
     * A GET that follows up to MAX_REDIRECTS redirects itself, checking and
     * pinning every hop. $prepare configures each hop's request; its second
     * argument says whether the hop is still on the first URL's origin, so
     * credentials are only sent there.
     *
     * @param  array<string, mixed>  $query
     * @param  (Closure(PendingRequest, bool): PendingRequest)|null  $prepare
     *
     * @throws RuntimeException when a hop is not a safe public https URL or there are too many redirects.
     */
    public function get(string $url, array $query = [], ?Closure $prepare = null): Response
    {
        $origin = $this->origin($url);

        for ($redirects = 0; ; $redirects++) {
            $request = $this->to($url);
            $request = $prepare === null ? $request : $prepare($request, $this->origin($url) === $origin);
            $response = $request->get($url, $query);
            $location = $response->header('Location');

            if (! in_array($response->status(), self::REDIRECT_STATUSES, true) || $location === '') {
                return $response;
            }

            if ($redirects >= self::MAX_REDIRECTS) {
                throw new RuntimeException('The service redirected too many times.');
            }

            $url = (string) UriResolver::resolve(Utils::uriFor($url), Utils::uriFor($location));
            $query = [];
        }
    }

    /**
     * @return array{allow_redirects: false, proxy: '', decode_content: false, curl: array<int, list<string>>}
     *
     * @throws RuntimeException
     */
    private function transport(string $url): array
    {
        if (strtolower((string) parse_url($url, PHP_URL_SCHEME)) !== 'https') {
            throw new RuntimeException('The Bluesky service URL must use https.');
        }

        $host = parse_url($url, PHP_URL_HOST);

        if (! is_string($host) || $host === '' || parse_url($url, PHP_URL_USER) !== null) {
            throw new RuntimeException('That Bluesky service URL is not allowed.');
        }

        return $this->guard->requestOptions($url);
    }

    private function origin(string $url): string
    {
        $parts = parse_url($url);

        return strtolower(($parts['host'] ?? '').':'.($parts['port'] ?? 443));
    }
}
