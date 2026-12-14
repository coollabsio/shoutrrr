<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Dto\Webhooks\WebhookAttempt;
use App\Enums\WebhookDeliveryStatus;
use App\Exceptions\WebhookAttemptFailed;
use App\Jobs\Contracts\ReleasableJob;
use App\Jobs\Middleware\LimitsWebhookTime;
use App\Jobs\Middleware\SkipsSettledDeliveries;
use App\Models\WebhookDelivery;
use App\Services\Webhooks\WebhookHealth;
use App\Services\Webhooks\WebhookSender;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\ThrottlesExceptions;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Sends one webhook delivery and retries it on a schedule.
 *
 * Attempts are counted on the delivery row, not by the queue, because a held or
 * time-capped job goes back on the queue without having been tried. A failed
 * attempt is thrown instead of released: to ThrottlesExceptions, a job that
 * releases itself looks like a success and clears the receiver's failure count.
 */
class DeliverWebhook implements ReleasableJob, ShouldQueue
{
    use Queueable;

    private const int GIVE_UP_AFTER_DAYS = 3;

    private const int QUEUE_EXPIRY_DAYS = 7;

    private const string ERROR_NOT_SENT = 'The delivery could not be sent.';

    public bool $deleteWhenMissingModels = true;

    public int $timeout = 20;

    /** Faults of our own, such as an unreadable secret. A failing receiver never counts here. */
    public int $maxExceptions = 3;

    public int $backoff = 300;

    /**
     * @param  string  $runId  The row's run_id when this job was queued. A resend gives the row a new one, which retires older jobs.
     */
    public function __construct(
        public WebhookDelivery $delivery,
        public string $runId,
        public bool $manual = false,
    ) {}

    /**
     * @return array<int, object>
     */
    public function middleware(): array
    {
        if ($this->manual) {
            return [new SkipsSettledDeliveries];
        }

        $webhookId = $this->delivery->webhook_id;
        $holdKey = WebhookHealth::holdKey($webhookId);

        return [
            new SkipsSettledDeliveries,
            new LimitsWebhookTime($webhookId),
            (new ThrottlesExceptions(WebhookHealth::HOLD_FAILURES, WebhookHealth::HOLD_SECONDS))
                ->withPrefix('')
                ->by($holdKey)
                ->when(fn (Throwable $e): bool => $e instanceof WebhookAttemptFailed)
                ->backoff(fn (Throwable $e): int => $e instanceof WebhookAttemptFailed ? $e->retryInMinutes : 0)
                ->deleteWhen(function (Throwable $e) use ($holdKey): bool {
                    if (! $e instanceof WebhookAttemptFailed || ! $e->final) {
                        return false;
                    }

                    // The middleware deletes before it counts, so count here.
                    RateLimiter::hit($holdKey, WebhookHealth::HOLD_SECONDS);

                    return true;
                }),
        ];
    }

    /**
     * Time-based, so a plain worker's --tries doesn't apply to held and capped jobs.
     */
    public function retryUntil(): DateTimeInterface
    {
        return ($this->manual ? now() : $this->delivery->created_at ?? now())->addDays(self::QUEUE_EXPIRY_DAYS);
    }

    /** When an automatic delivery stops being worth retrying. */
    public function deadline(): DateTimeInterface
    {
        return ($this->delivery->created_at ?? now())->addDays(self::GIVE_UP_AFTER_DAYS);
    }

    /**
     * @throws WebhookAttemptFailed when an automatic run's receiver failed.
     */
    public function handle(WebhookSender $sender, WebhookHealth $health): void
    {
        if ($this->manual) {
            $this->runOnce($sender, $health);

            return;
        }

        $webhook = $this->delivery->webhook;
        $attempt = $sender->send($webhook, $this->delivery);

        if ($attempt->succeeded()) {
            if ($this->recordSuccess($attempt)) {
                $health->succeeded($webhook);
            }

            return;
        }

        $retryInMinutes = $this->minutesUntilRetry($attempt);

        // False when the row was resent, switched off or counted by another worker mid-send:
        // this job is then done, and has no say over the webhook.
        $recorded = $this->recordFailure($attempt, $retryInMinutes);

        if ($recorded) {
            $health->failed($webhook, $attempt);
        }

        if (! $recorded || $retryInMinutes === null || ! $webhook->isEnabled()) {
            throw new WebhookAttemptFailed(final: true);
        }

        throw new WebhookAttemptFailed($retryInMinutes);
    }

    /**
     * Runs after repeated faults of our own, or when no worker ran for QUEUE_EXPIRY_DAYS.
     */
    public function failed(Throwable $e): void
    {
        $this->giveUp(self::ERROR_NOT_SENT);
    }

    /**
     * Mark the delivery failed, unless it was settled or resent since.
     */
    public function giveUp(string $error): void
    {
        $this->pendingRow()->update([
            'status' => WebhookDeliveryStatus::Failed,
            'error' => $error,
            'next_attempt_at' => null,
        ]);
    }

    /**
     * A person asked for this send and sees the result, so it is tried once and
     * a failure says nothing about the webhook's health.
     */
    private function runOnce(WebhookSender $sender, WebhookHealth $health): void
    {
        $webhook = $this->delivery->webhook;

        try {
            $attempt = $sender->send($webhook, $this->delivery);
        } catch (Throwable $e) {
            report($e);
            $this->giveUp(self::ERROR_NOT_SENT);

            return;
        }

        if (! $attempt->succeeded()) {
            $this->recordFailure($attempt, null);
        } elseif ($this->recordSuccess($attempt)) {
            $health->succeeded($webhook);
        }
    }

    /**
     * Whole minutes until the next try, or null when this was the last one.
     */
    private function minutesUntilRetry(WebhookAttempt $attempt): ?int
    {
        $minutes = config('webhooks.retry_minutes')[$this->delivery->attempts] ?? null;

        if ($minutes === null || $attempt->gone()) {
            return null;
        }

        $minutes = max(
            random_int($minutes, intdiv($minutes * 11, 10)),
            (int) ceil(($attempt->retryAfterSeconds ?? 0) / 60),
        );

        return now()->addMinutes($minutes)->greaterThan($this->deadline()) ? null : $minutes;
    }

    private function recordSuccess(WebhookAttempt $attempt): bool
    {
        return $this->record($this->pendingRow(), $attempt, [
            'status' => WebhookDeliveryStatus::Delivered,
            'next_attempt_at' => null,
            'delivered_at' => now(),
        ]);
    }

    private function recordFailure(WebhookAttempt $attempt, ?int $retryInMinutes): bool
    {
        // Matching the count we started from lets only one of two workers record this attempt.
        return $this->record($this->pendingRow()->where('attempts', $this->delivery->attempts), $attempt, [
            'status' => $retryInMinutes === null ? WebhookDeliveryStatus::Failed : WebhookDeliveryStatus::Pending,
            'next_attempt_at' => $retryInMinutes === null ? null : now()->addMinutes($retryInMinutes),
        ]);
    }

    /**
     * @param  Builder<WebhookDelivery>  $row
     * @param  array<string, mixed>  $outcome
     */
    private function record(Builder $row, WebhookAttempt $attempt, array $outcome): bool
    {
        return $row->increment('attempts', 1, [
            'response_code' => $attempt->status,
            'response_excerpt' => $attempt->excerpt,
            'error' => $attempt->error,
            'duration_ms' => $attempt->durationMs,
            ...$outcome,
        ]) === 1;
    }

    /**
     * The row, only while it is still this run's to settle.
     *
     * @return Builder<WebhookDelivery>
     */
    private function pendingRow(): Builder
    {
        return WebhookDelivery::withoutGlobalScopes()
            ->whereKey($this->delivery->getKey())
            ->where('status', WebhookDeliveryStatus::Pending)
            ->where('run_id', $this->runId);
    }
}
