<?php

declare(strict_types=1);

namespace App\Services\Webhooks;

use App\Dto\Webhooks\WebhookAttempt;
use App\Enums\WebhookDeliveryStatus;
use App\Enums\WebhookDisabledReason;
use App\Models\User;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Models\Workspace;
use App\Notifications\WebhookDisabledNotification;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Tracks whether a webhook's receiver works: its failing streak, the hold on a
 * failing receiver, and switching a dead one off. Several workers report at
 * once, so every change is one conditional update, never a read then a save.
 */
class WebhookHealth
{
    /** Failures within HOLD_SECONDS that put a webhook's other deliveries on hold. */
    public const int HOLD_FAILURES = 3;

    public const int HOLD_SECONDS = 600;

    private const int FAILING_DAYS = 5;

    public static function holdKey(string $webhookId): string
    {
        return "webhook-hold:{$webhookId}";
    }

    public function succeeded(Webhook $webhook): void
    {
        $this->row($webhook)->update(['first_failed_at' => null, 'last_delivered_at' => now()]);

        $this->liftHold($webhook);
    }

    /**
     * @param  Webhook  $webhook  As it was when the request was sent. If its URL has been changed since, the failure is ignored.
     */
    public function failed(Webhook $webhook, WebhookAttempt $attempt): void
    {
        if ($attempt->gone()) {
            $this->switchOff($webhook, WebhookDisabledReason::Gone, calledUrl: $webhook->url);

            return;
        }

        $this->row($webhook)
            ->where('url', $webhook->url)
            ->whereNull('first_failed_at')
            ->update(['first_failed_at' => now()]);

        $this->switchOff($webhook, WebhookDisabledReason::Failing, calledUrl: $webhook->url, failingSince: now()->subDays(self::FAILING_DAYS));
    }

    public function disable(Webhook $webhook, WebhookDisabledReason $reason): void
    {
        $this->switchOff($webhook, $reason);
    }

    public function liftHold(Webhook $webhook): void
    {
        RateLimiter::clear(self::holdKey($webhook->id));
    }

    /**
     * Switch the webhook off unless another worker already did. With $calledUrl,
     * only while that is still its URL; with $failingSince, only if its streak
     * started by then and hasn't ended.
     */
    private function switchOff(Webhook $webhook, WebhookDisabledReason $reason, ?string $calledUrl = null, ?DateTimeInterface $failingSince = null): void
    {
        $changes = ['disabled_at' => now(), 'disabled_reason' => $reason];

        // The first statement is a write on purpose: SQLite then takes its write lock up front.
        $switchedOff = DB::transaction(function () use ($webhook, $changes, $calledUrl, $failingSince): bool {
            $updated = $this->row($webhook)
                ->whereNull('disabled_at')
                ->when($calledUrl, fn (Builder $query) => $query->where('url', $calledUrl))
                ->when($failingSince, fn (Builder $query) => $query->where('first_failed_at', '<=', $failingSince))
                ->update($changes);

            if ($updated === 0) {
                return false;
            }

            WebhookDelivery::withoutGlobalScopes()
                ->where('webhook_id', $webhook->id)
                ->where('status', WebhookDeliveryStatus::Pending)
                ->update([
                    'status' => WebhookDeliveryStatus::Failed,
                    'error' => WebhookDelivery::ERROR_TURNED_OFF,
                    'next_attempt_at' => null,
                ]);

            return true;
        });

        if (! $switchedOff) {
            return;
        }

        $webhook->forceFill($changes)->syncOriginalAttributes(array_keys($changes));

        if ($reason !== WebhookDisabledReason::Manual) {
            $this->notify($webhook, $reason);
        }
    }

    private function notify(Webhook $webhook, WebhookDisabledReason $reason): void
    {
        $workspace = Workspace::query()->find($webhook->workspace_id);

        if ($workspace === null) {
            return;
        }

        $creatorIsMember = $workspace->members()->where('user_id', $webhook->created_by_user_id)->exists();
        $recipientIds = array_unique(array_filter([
            $workspace->owner_id,
            $creatorIsMember ? $webhook->created_by_user_id : null,
        ]));

        Notification::send(
            User::query()->whereKey($recipientIds)->get(),
            new WebhookDisabledNotification($workspace->id, $webhook->name, $reason),
        );
    }

    /**
     * @return Builder<Webhook>
     */
    private function row(Webhook $webhook): Builder
    {
        return Webhook::withoutGlobalScopes()->whereKey($webhook->id);
    }
}
