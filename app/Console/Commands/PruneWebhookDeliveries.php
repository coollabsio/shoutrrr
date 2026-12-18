<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\WebhookDeliveryStatus;
use App\Jobs\DeliverWebhook;
use App\Models\WebhookDelivery;
use Closure;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * Keeps the webhook delivery log to its retention window and settles pending
 * deliveries that no queued job will ever finish.
 */
class PruneWebhookDeliveries extends Command
{
    private const int CHUNK = 500;

    protected $signature = 'shoutrrr:prune-webhook-deliveries';

    protected $description = 'Delete finished webhook deliveries past the retention window, and fail pending ones whose queue job was lost.';

    public function handle(): int
    {
        // Pruned first, so an old delivery found lost in this run can still be resent until the next one.
        $pruned = $this->pruneFinished();
        $lost = $this->failLost();

        $this->info("Pruned {$pruned} webhook deliveries. Marked {$lost} as lost by the queue.");

        return self::SUCCESS;
    }

    private function pruneFinished(): int
    {
        $cutoff = now()->subDays((int) config('webhooks.retention_days'));

        return $this->inChunks(
            static fn (): Builder => WebhookDelivery::withoutGlobalScopes()
                ->whereIn('status', [WebhookDeliveryStatus::Delivered, WebhookDeliveryStatus::Failed])
                ->where('created_at', '<', $cutoff),
            static fn (Builder $rows): int => $rows->delete(),
        );
    }

    /**
     * A job expires QUEUE_EXPIRY_DAYS after the event, or after the resend for a
     * manual run. Both are at or before that long after the row's last change, so
     * an older pending row has no job left. The extra hour covers a run that
     * started just before its job expired.
     */
    private function failLost(): int
    {
        $cutoff = now()->subDays(DeliverWebhook::QUEUE_EXPIRY_DAYS)->subHour();

        return $this->inChunks(
            static fn (): Builder => WebhookDelivery::withoutGlobalScopes()
                ->where('status', WebhookDeliveryStatus::Pending)
                ->where('updated_at', '<', $cutoff),
            static fn (Builder $rows): int => $rows->update([
                'status' => WebhookDeliveryStatus::Failed,
                'error' => WebhookDelivery::ERROR_LOST,
                'next_attempt_at' => null,
            ]),
        );
    }

    /**
     * Change every matching row, some at a time, because the log can be large.
     * The change repeats the conditions, so a row resent after it was picked is
     * left alone.
     *
     * @param  Closure(): Builder<WebhookDelivery>  $matching
     * @param  Closure(Builder<WebhookDelivery>): int  $change  Must leave its rows no longer matching.
     */
    private function inChunks(Closure $matching, Closure $change): int
    {
        $changed = 0;

        while (($ids = $matching()->limit(self::CHUNK)->pluck('id')->all()) !== []) {
            $changed += $change($matching()->whereKey($ids));
        }

        return $changed;
    }
}
