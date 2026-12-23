<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\Platform;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Response;
use RuntimeException;

/**
 * Downloads an MP4 from a user-supplied URL with the same SSRF protections as
 * SafeImageFetcher (scheme allow-list, private-range rejection, IP pinning,
 * redirects followed only through the same checks, no environment proxy, size
 * cap enforced while streaming and again while unpacking a body the server
 * compressed unasked), but capped at the video ceiling and validated by the
 * ISO-BMFF `ftyp` box rather than by image headers.
 */
class SafeVideoFetcher
{
    /**
     * The most fetch() holds in memory. The video ceiling (1 GiB by default)
     * is far above memory_limit, and fetch() keeps the whole body as a string,
     * so it is capped lower; larger videos go through fetchToFile().
     */
    public const int IN_MEMORY_MAX_BYTES = 32 * 1024 * 1024;

    private readonly PublicUrlGuard $guard;

    private readonly BoundedContentDecoder $decoder;

    public function __construct(private readonly HttpFactory $http, ?PublicUrlGuard $guard = null, ?BoundedContentDecoder $decoder = null)
    {
        $this->guard = $guard ?? app(PublicUrlGuard::class);
        $this->decoder = $decoder ?? app(BoundedContentDecoder::class);
    }

    /**
     * Download a short clip into memory, up to the video ceiling or
     * IN_MEMORY_MAX_BYTES, whichever is lower.
     *
     * @return array{bytes: string, mime: string}
     *
     * @throws RuntimeException if the URL is blocked or the response is not an MP4.
     */
    public function fetch(string $url): array
    {
        $ceiling = min($this->ceiling(), self::IN_MEMORY_MAX_BYTES);

        $response = $this->get($url, 20, 'Clip exceeds the maximum allowed video size.', $ceiling);

        // Check the advertised length BEFORE materialising the body. body()
        // buffers the whole response into a PHP string, so a clip larger than
        // memory_limit would raise a fatal allocation error — which is not a
        // RuntimeException, so the controllers' catch would miss it and the
        // caller would get a bare 500 instead of a clean message.
        $advertised = $response->header('Content-Length');

        if ($advertised !== '' && (int) $advertised > $ceiling) {
            throw new RuntimeException('Clip exceeds the maximum allowed video size.');
        }

        $bytes = $this->decoder->decode($response->body(), $response->header('Content-Encoding'), $ceiling, 'Clip exceeds the maximum allowed video size.');

        // Still check the real length: Content-Length is optional, and a
        // chunked response can omit or understate it.
        if (strlen($bytes) > $ceiling) {
            throw new RuntimeException('Clip exceeds the maximum allowed video size.');
        }

        // Same check PostVideoUploadController applies to direct-to-storage
        // uploads: an ISO-BMFF `ftyp` box at offset 4.
        if (substr($bytes, 4, 4) !== 'ftyp') {
            throw new RuntimeException('The downloaded clip is not a valid MP4 video.');
        }

        return ['bytes' => $bytes, 'mime' => 'video/mp4'];
    }

    /**
     * Stream an MP4 straight to $path instead of into memory, for videos that
     * can be far larger than memory_limit. Same SSRF guards and size ceiling.
     *
     * @throws RuntimeException if the URL is blocked or the file is not an MP4.
     */
    public function fetchToFile(string $url, string $path): void
    {
        $ceiling = $this->ceiling();

        $response = $this->get($url, 300, 'Video exceeds the maximum allowed video size.', $ceiling, ['sink' => $path]);
        $this->decoder->decodeFile($path, $response->header('Content-Encoding'), $ceiling, 'Video exceeds the maximum allowed video size.');

        if ((int) filesize($path) > $ceiling) {
            throw new RuntimeException('Video exceeds the maximum allowed video size.');
        }

        $head = (string) file_get_contents($path, length: 12);
        if (substr($head, 4, 4) !== 'ftyp') {
            throw new RuntimeException('The downloaded video is not a valid MP4.');
        }
    }

    private function ceiling(): int
    {
        return (int) config('media.max_video_bytes', Platform::maxVideoBytesCeiling());
    }

    /**
     * The transfer is aborted once the advertised or received size passes the
     * ceiling. No compressed body is requested and curl does not unpack one (the
     * caller unpacks it under the same ceiling), and no environment proxy can
     * bypass the address pin.
     *
     * @param  array<string, mixed>  $options
     *
     * @throws RuntimeException
     */
    private function get(string $url, int $timeout, string $tooLargeMessage, int $ceiling, array $options = []): Response
    {
        $scheme = parse_url($url, PHP_URL_SCHEME);
        if (! in_array($scheme, ['http', 'https'], true)) {
            throw new RuntimeException('Video URL must use http or https.');
        }

        $rawHost = parse_url($url, PHP_URL_HOST);
        if (! is_string($rawHost) || $rawHost === '') {
            throw new RuntimeException('Video URL has no host.');
        }

        $transport = $this->guard->requestOptions($url);

        $tooLarge = false;

        try {
            $response = $this->http
                ->timeout($timeout)
                ->connectTimeout(5)
                ->withMiddleware($this->guard->middleware())
                ->withOptions([
                    ...$transport,
                    ...$this->guard->redirectOptions(),
                    'progress' => static function (int $total, int $received) use ($ceiling, $tooLargeMessage, &$tooLarge): void {
                        if ($total > $ceiling || $received > $ceiling) {
                            $tooLarge = true;

                            throw new RuntimeException($tooLargeMessage);
                        }
                    },
                    ...$options,
                ])
                ->get($url);
        } catch (ConnectionException) {
            // The abort above reaches us re-wrapped as a connection error.
            throw new RuntimeException($tooLarge ? $tooLargeMessage : 'Could not connect to the video host.');
        }

        if (! $response->successful()) {
            throw new RuntimeException('Could not download the clip (HTTP '.$response->status().').');
        }

        return $response;
    }
}
