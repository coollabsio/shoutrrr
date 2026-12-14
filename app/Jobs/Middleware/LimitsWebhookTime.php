<?php

declare(strict_types=1);

namespace App\Jobs\Middleware;

use App\Jobs\Contracts\ReleasableJob;
use Closure;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Caps the worker time webhook sends may use per minute, for one webhook and
 * for the whole instance, because the same workers publish posts. Jobs over the
 * cap go back on the queue, spread out, without calling the receiver.
 */
class LimitsWebhookTime
{
    public const string INSTANCE_KEY = 'webhook-time:instance';

    public function __construct(private readonly string $webhookId) {}

    public static function webhookKey(string $webhookId): string
    {
        return "webhook-time:{$webhookId}";
    }

    public function handle(ReleasableJob $job, Closure $next): mixed
    {
        $budgets = [
            self::webhookKey($this->webhookId) => (int) config('webhooks.seconds_per_minute_per_webhook'),
            self::INSTANCE_KEY => (int) config('webhooks.seconds_per_minute'),
        ];

        foreach ($budgets as $key => $seconds) {
            if (RateLimiter::tooManyAttempts($key, max(1, $seconds) * 1000)) {
                return $job->release(RateLimiter::availableIn($key) + random_int(1, 120));
            }
        }

        $startedAt = hrtime(true);

        try {
            return $next($job);
        } finally {
            $elapsedMs = (int) ((hrtime(true) - $startedAt) / 1_000_000);

            foreach (array_keys($budgets) as $key) {
                RateLimiter::increment($key, 60, $elapsedMs);
            }
        }
    }
}
