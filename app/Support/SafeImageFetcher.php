<?php

declare(strict_types=1);

namespace App\Support;

use App\Support\Concerns\PinsCurlResolution;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use RuntimeException;

/**
 * Downloads an image from a user-supplied URL with SSRF protections: scheme
 * allow-list, host/DNS private-range rejection, IP pinning, size cap, and
 * content-type + magic-byte validation.
 *
 * Redirect safety: redirects are disabled (`allow_redirects: false`) so a public
 * URL cannot 302 to a private host that bypasses the pre-fetch check.
 *
 * DNS-rebinding safety: the hostname is resolved once and validated, then curl is
 * pinned to that exact IP via CURLOPT_RESOLVE. This closes the time-of-check /
 * time-of-use gap where an attacker-controlled short-TTL record could return a
 * public IP for our check and a private IP for curl's own connect-time lookup. TLS
 * SNI and certificate verification still use the original hostname, so HTTPS is
 * unaffected. Environment proxies are ignored, because a proxy would resolve the
 * host itself and bypass the pin.
 *
 * Size safety: a compressed body is never requested or unpacked, so the bytes on
 * the wire are the bytes kept, and the transfer is aborted as soon as they pass
 * the cap instead of after the whole body has been buffered.
 */
class SafeImageFetcher
{
    use PinsCurlResolution;

    private const int MAX_BYTES = 8 * 1024 * 1024; // 8 MiB

    private const array ALLOWED_MIME = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

    private readonly PublicUrlGuard $guard;

    public function __construct(private readonly HttpFactory $http, ?PublicUrlGuard $guard = null)
    {
        $this->guard = $guard ?? app(PublicUrlGuard::class);
    }

    /**
     * Fetch an image from the given URL after SSRF validation.
     *
     * @return array{bytes: string, mime: string}
     *
     * @throws RuntimeException if the URL is blocked or the response is not a valid image.
     */
    public function fetch(string $url): array
    {
        $scheme = parse_url($url, PHP_URL_SCHEME);
        if (! in_array($scheme, ['http', 'https'], true)) {
            throw new RuntimeException('Image URL must use http or https.');
        }

        $rawHost = parse_url($url, PHP_URL_HOST);
        if (! is_string($rawHost) || $rawHost === '') {
            throw new RuntimeException('Image URL has no host.');
        }

        $host = strtolower(trim($rawHost, '[]'));
        $ips = $this->guard->addresses($host);

        $tooLarge = false;

        try {
            $response = $this->http
                ->timeout(10)
                ->connectTimeout(5)
                ->withOptions([
                    'allow_redirects' => false,
                    'proxy' => '',
                    'decode_content' => false,
                    'curl' => $this->pinnedResolution($host, (string) $scheme, $url, $ips),
                    'progress' => static function (int $total, int $received) use (&$tooLarge): void {
                        if ($total > self::MAX_BYTES || $received > self::MAX_BYTES) {
                            $tooLarge = true;

                            throw new RuntimeException('Image exceeds the 8 MiB limit.');
                        }
                    },
                ])
                ->get($url);
        } catch (ConnectionException) {
            // The abort above reaches us re-wrapped as a connection error.
            throw new RuntimeException($tooLarge ? 'Image exceeds the 8 MiB limit.' : 'Could not connect to the image host.');
        }

        if (! $response->successful()) {
            throw new RuntimeException('Could not download the image (HTTP '.$response->status().').');
        }

        $bytes = $response->body();
        if (strlen($bytes) > self::MAX_BYTES) {
            throw new RuntimeException('Image exceeds the 8 MiB limit.');
        }

        $info = @getimagesizefromstring($bytes);
        if ($info === false || ! in_array($info['mime'], self::ALLOWED_MIME, true)) {
            throw new RuntimeException('URL did not return a supported image (jpeg, png, webp, gif).');
        }

        return ['bytes' => $bytes, 'mime' => (string) $info['mime']];
    }
}
