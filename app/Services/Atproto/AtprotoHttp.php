<?php

declare(strict_types=1);

namespace App\Services\Atproto;

use App\Support\PublicUrlGuard;
use App\Support\RefusedHostException;
use Closure;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\PendingRequest;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

/**
 * The HTTP client for every Bluesky request. Use it like the HTTP factory: each
 * call starts a pending request. Whatever URL that request is finally sent to,
 * and every redirect hop after it (at most PublicUrlGuard::MAX_REDIRECTS), must be https; its
 * host is resolved and checked by PublicUrlGuard at send time and the
 * connection is pinned to the checked address. The PDS, handle domain and
 * authorization server come from data the account holder controls (a DID
 * document, a handle, OAuth metadata) and their DNS can change after connect,
 * so a rebinding answer, an environment proxy or a redirect cannot reach an
 * internal address. Bluesky's own hosts go through the same check and pass it.
 * Self-hosters can allow private addresses (services.bluesky.allow_private_networks);
 * https is required either way. Only reads (GET, HEAD) follow redirects: a
 * redirect answer to anything else is returned as it is, so a body that may
 * carry credentials is never re-sent to another host.
 *
 * A host that does not resolve fails like an unreachable one
 * (ConnectionException); a refused host throws RefusedHostException.
 *
 * @mixin PendingRequest
 */
class AtprotoHttp
{
    public function __construct(
        private readonly HttpFactory $http,
        private readonly PublicUrlGuard $guard,
    ) {}

    /**
     * @param  array<int, mixed>  $parameters
     */
    public function __call(string $method, array $parameters): mixed
    {
        return $this->http
            ->withOptions(['allow_redirects' => [...$this->guard->redirectOptions()['allow_redirects'], 'protocols' => ['https']]])
            ->withMiddleware($this->guard->middleware((bool) config('services.bluesky.allow_private_networks'), $this->assertBlueskyUrl(...)))
            ->withMiddleware($this->followRedirectsOnlyForReads())
            ->{$method}(...$parameters);
    }

    /**
     * Refuse a URL these requests may not call.
     *
     * @throws RuntimeException with a message that is safe to show the user.
     */
    public function assertAllowed(string $url): void
    {
        $this->assertBlueskyUrl($url);
        $this->guard->requestOptions($url, (bool) config('services.bluesky.allow_private_networks'));
    }

    /**
     * A redirect answer to anything but a read is returned without its Location,
     * so it is not followed and a body that may carry credentials is never
     * re-sent to another host.
     */
    private function followRedirectsOnlyForReads(): Closure
    {
        return fn (callable $handler): Closure => function (RequestInterface $request, array $options) use ($handler): PromiseInterface {
            $promise = $handler($request, $options);

            if (in_array(strtoupper($request->getMethod()), ['GET', 'HEAD'], true)) {
                return $promise;
            }

            return $promise->then(
                fn (ResponseInterface $response): ResponseInterface => $response->getStatusCode() >= 300 && $response->getStatusCode() < 400
                    ? $response->withoutHeader('Location')
                    : $response,
            );
        };
    }

    /**
     * @throws RefusedHostException unless the URL is https with a host and no userinfo.
     */
    private function assertBlueskyUrl(string $url): void
    {
        if (strtolower((string) parse_url($url, PHP_URL_SCHEME)) !== 'https') {
            throw new RefusedHostException('The Bluesky service URL must use https.');
        }

        $host = parse_url($url, PHP_URL_HOST);

        if (! is_string($host) || $host === '' || parse_url($url, PHP_URL_USER) !== null) {
            throw new RefusedHostException('That Bluesky service URL is not allowed.');
        }
    }
}
