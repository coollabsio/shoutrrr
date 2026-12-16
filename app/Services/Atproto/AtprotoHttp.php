<?php

declare(strict_types=1);

namespace App\Services\Atproto;

use App\Support\PublicUrlGuard;
use App\Support\RefusedHostException;
use App\Support\UnresolvableHostException;
use Closure;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\PendingRequest;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

/**
 * The HTTP client for every Bluesky request. Use it like the HTTP factory: each
 * call starts a pending request. Whatever URL that request is finally sent to,
 * and every redirect hop after it (at most MAX_REDIRECTS), must be https; its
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
    public const int MAX_REDIRECTS = 3;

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
            ->withOptions(['allow_redirects' => ['max' => self::MAX_REDIRECTS, 'referer' => false, 'track_redirects' => false]])
            ->withMiddleware($this->guardEveryRequest())
            ->{$method}(...$parameters);
    }

    /**
     * Refuse a URL these requests may not call.
     *
     * @throws RuntimeException with a message that is safe to show the user.
     */
    public function assertAllowed(string $url): void
    {
        $this->transport($url);
    }

    private function guardEveryRequest(): Closure
    {
        return fn (callable $handler): Closure => function (RequestInterface $request, array $options) use ($handler): mixed {
            try {
                $transport = $this->transport((string) $request->getUri());
            } catch (UnresolvableHostException $e) {
                throw new ConnectException($e->getMessage(), $request, $e);
            }

            $options['proxy'] = $transport['proxy'];
            $options['decode_content'] = $transport['decode_content'];
            $options['curl'] = array_replace($options['curl'] ?? [], $transport['curl']);

            $isRead = in_array(strtoupper($request->getMethod()), ['GET', 'HEAD'], true);

            return $handler($request, $options)->then(
                fn (ResponseInterface $response): ResponseInterface => ! $isRead && $response->getStatusCode() >= 300 && $response->getStatusCode() < 400
                    ? $response->withoutHeader('Location')
                    : $response,
            );
        };
    }

    /**
     * @return array{allow_redirects: false, proxy: '', decode_content: false, curl: array<int, list<string>>}
     *
     * @throws RuntimeException
     */
    private function transport(string $url): array
    {
        if (strtolower((string) parse_url($url, PHP_URL_SCHEME)) !== 'https') {
            throw new RefusedHostException('The Bluesky service URL must use https.');
        }

        $host = parse_url($url, PHP_URL_HOST);

        if (! is_string($host) || $host === '' || parse_url($url, PHP_URL_USER) !== null) {
            throw new RefusedHostException('That Bluesky service URL is not allowed.');
        }

        return $this->guard->requestOptions($url, (bool) config('services.bluesky.allow_private_networks'));
    }
}
