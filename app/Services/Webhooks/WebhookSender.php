<?php

declare(strict_types=1);

namespace App\Services\Webhooks;

use App\Dto\Webhooks\WebhookAttempt;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Support\AppVersion;
use App\Support\Concerns\PinsCurlResolution;
use App\Support\PublicUrlGuard;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\RequestException;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Sentry\Breadcrumb;
use Sentry\SentrySdk;
use Throwable;

/**
 * Makes exactly one signed, address-checked POST for a delivery. It resolves
 * and validates the host on every call and pins the connection to the address
 * it validated. Retries and bookkeeping belong to the caller.
 */
class WebhookSender
{
    use PinsCurlResolution;

    private const int EXCERPT_BYTES = 1024;

    /** Past this many received bytes the transfer is aborted; the status is already known by then. */
    private const int MAX_READ_BYTES = 65536;

    private const int MAX_RETRY_AFTER_SECONDS = 86400;

    private static int $sending = 0;

    public function __construct(
        private readonly HttpFactory $http,
        private readonly PublicUrlGuard $guard,
        private readonly WebhookSigner $signer,
    ) {}

    /**
     * Sentry's before_breadcrumb hook (see config/sentry.php): drops the HTTP breadcrumb of a webhook send.
     */
    public static function beforeBreadcrumb(Breadcrumb $breadcrumb): ?Breadcrumb
    {
        return self::$sending > 0 ? null : $breadcrumb;
    }

    /**
     * Refuse a URL a webhook may not call.
     *
     * @throws RuntimeException with a message that is safe to show the user.
     */
    public function assertAllowedUrl(string $url): void
    {
        $this->validate($url);
    }

    public function send(Webhook $webhook, WebhookDelivery $delivery): WebhookAttempt
    {
        $startedAt = hrtime(true);
        $elapsedMs = static fn (): int => (int) ((hrtime(true) - $startedAt) / 1_000_000);

        try {
            ['host' => $host, 'scheme' => $scheme, 'ips' => $ips] = $this->validate($webhook->url);
        } catch (RuntimeException $e) {
            return new WebhookAttempt(null, null, $e->getMessage(), $elapsedMs());
        }

        $timeout = max(1, (int) config('webhooks.timeout'));
        $timestamp = time();
        // Outside the try on purpose: an undecryptable secret is a fault to surface, not a failed request.
        $signature = $this->signer->sign($webhook->signingSecrets(), $delivery->id, $timestamp, $delivery->body);
        $captured = ['status' => null, 'retryAfter' => null];
        $sink = fopen('php://temp', 'w+');

        // Webhook URLs carry secrets. Keep them out of Sentry for these sends only: no span or breadcrumb
        // (the hub's span is cleared and beforeBreadcrumb() drops the breadcrumb) and no trace headers.
        $hub = SentrySdk::getCurrentHub();
        $span = $hub->getSpan();
        $hub->setSpan(null);
        self::$sending++;

        try {
            $response = $this->http
                ->withHeaders([
                    'webhook-id' => $delivery->id,
                    'webhook-timestamp' => (string) $timestamp,
                    'webhook-signature' => $signature,
                    'User-Agent' => rtrim('Shoutrrr-Webhooks/'.AppVersion::current(), '/'),
                ])
                ->withBody($delivery->body, 'application/json')
                ->timeout($timeout)
                ->connectTimeout(min(5, $timeout))
                ->withRequestMiddleware(static fn (RequestInterface $request): RequestInterface => $request
                    ->withoutHeader('sentry-trace')
                    ->withoutHeader('baggage'))
                ->withOptions([
                    'allow_redirects' => false,
                    // An environment proxy would resolve the host itself and bypass the address pin.
                    'proxy' => '',
                    // Never ask for or unpack a compressed body: a small one can expand without limit.
                    'decode_content' => false,
                    'curl' => $this->pinnedResolution($host, $scheme, $webhook->url, $ips),
                    'sink' => $sink,
                    'on_headers' => static function (ResponseInterface $response) use (&$captured): void {
                        $captured = $response->getStatusCode() < 200
                            ? ['status' => null, 'retryAfter' => null]
                            : ['status' => $response->getStatusCode(), 'retryAfter' => $response->getHeaderLine('Retry-After')];
                    },
                    'progress' => static function (int $total, int $received): void {
                        if ($received > self::MAX_READ_BYTES) {
                            throw new RuntimeException('Response too large.');
                        }
                    },
                ])
                ->post($webhook->url);

            return $this->attemptFrom(
                $response->status(),
                $response->header('Retry-After'),
                $this->excerpt($this->readSink($sink) ?? $response->body()),
                $elapsedMs(),
            );
        } catch (ConnectionException|RequestException $e) {
            // Aborting a long or cut-short body surfaces as a connection error (a RequestException for a 4xx/5xx); the status captured from the headers decides.
            if ($captured['status'] !== null) {
                return $this->attemptFrom($captured['status'], $captured['retryAfter'], $this->excerpt($this->readSink($sink)), $elapsedMs());
            }

            return new WebhookAttempt(null, null, $this->describeFailure($e, $timeout), $elapsedMs());
        } finally {
            self::$sending--;
            $hub->setSpan($span);

            if (is_resource($sink)) {
                fclose($sink);
            }
        }
    }

    /**
     * @return array{host: string, scheme: string, ips: non-empty-list<string>}
     *
     * @throws RuntimeException
     */
    private function validate(string $url): array
    {
        $parts = parse_url($url);
        if ($parts === false) {
            throw new RuntimeException('That URL is not valid.');
        }

        $allowPrivate = (bool) config('webhooks.allow_private_networks');
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));

        if ($scheme !== 'https' && ! ($allowPrivate && $scheme === 'http')) {
            throw new RuntimeException('Webhook URLs must use https.');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new RuntimeException('Webhook URLs cannot contain a username or password.');
        }

        $host = (string) ($parts['host'] ?? '');
        if ($host === '') {
            throw new RuntimeException('Webhook URL has no host.');
        }

        $host = strtolower(trim($host, '[]'));

        return ['host' => $host, 'scheme' => $scheme, 'ips' => $this->guard->addresses($host, $allowPrivate)];
    }

    private function attemptFrom(int $status, ?string $retryAfter, ?string $excerpt, int $durationMs): WebhookAttempt
    {
        $succeeded = $status >= 200 && $status < 300;

        return new WebhookAttempt(
            $status,
            $excerpt,
            $succeeded ? null : "Returned HTTP {$status}.",
            $durationMs,
            in_array($status, [429, 503], true) ? $this->parseRetryAfter($retryAfter) : null,
        );
    }

    private function parseRetryAfter(?string $value): ?int
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        if (ctype_digit($value)) {
            return min((int) $value, self::MAX_RETRY_AFTER_SECONDS);
        }

        $date = DateTimeImmutable::createFromFormat('D, d M Y H:i:s \\G\\M\\T', $value, new DateTimeZone('UTC'));

        return $date === false ? null : min(max(0, $date->getTimestamp() - time()), self::MAX_RETRY_AFTER_SECONDS);
    }

    /**
     * @param  resource|false  $sink
     */
    private function readSink($sink): ?string
    {
        if (! is_resource($sink)) {
            return null;
        }

        rewind($sink);
        $contents = stream_get_contents($sink, self::EXCERPT_BYTES * 4);

        return $contents === false || $contents === '' ? null : $contents;
    }

    /**
     * Up to 1 KB of the body as valid UTF-8 without control characters, so it saves on any database.
     */
    private function excerpt(?string $body): ?string
    {
        if ($body === null || $body === '') {
            return null;
        }

        $clean = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', mb_scrub(mb_strcut($body, 0, self::EXCERPT_BYTES, 'UTF-8'), 'UTF-8'));

        return $clean === '' ? null : $clean;
    }

    /**
     * A message that is safe to store: connection errors embed the URL, so none of their text is kept.
     */
    private function describeFailure(Throwable $e, int $timeout): string
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if (preg_match('/cURL error 28\b/', $cause->getMessage()) === 1) {
                return "Timed out after {$timeout} seconds.";
            }
        }

        return $e instanceof ConnectionException ? 'Could not connect.' : 'The request failed.';
    }
}
