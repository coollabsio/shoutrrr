<?php

declare(strict_types=1);

namespace App\Dto\Webhooks;

/**
 * The outcome of one send. `error` is safe to store and show: it never holds
 * the URL, its query string or a secret.
 */
final readonly class WebhookAttempt
{
    public function __construct(
        public ?int $status,
        public ?string $excerpt,
        public ?string $error,
        public int $durationMs,
        public ?int $retryAfterSeconds = null,
    ) {}

    public function succeeded(): bool
    {
        return $this->status !== null && $this->status >= 200 && $this->status < 300;
    }

    public function gone(): bool
    {
        return $this->status === 410;
    }
}
