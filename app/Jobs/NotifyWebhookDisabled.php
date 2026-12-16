<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\WebhookDisabledReason;
use App\Models\User;
use App\Models\Webhook;
use App\Models\Workspace;
use App\Notifications\WebhookDisabledNotification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Tells the workspace owner, and the member who created the webhook, that it was
 * turned off. It is queued inside the transaction that turns the webhook off, so
 * the notice is kept exactly when the switch-off is, and a failed send is tried again.
 */
class NotifyWebhookDisabled implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public function __construct(public string $webhookId, public WebhookDisabledReason $reason) {}

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [10, 60, 300, 900];
    }

    public function handle(): void
    {
        $webhook = $this->stillOff();

        if ($webhook === null) {
            return;
        }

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
            new WebhookDisabledNotification($workspace->id, $webhook->name, $this->reason),
        );
    }

    /**
     * The webhook while it is still off for this reason. The locking read waits for
     * the switch-off to commit when a queue other than the database one ran this early.
     */
    private function stillOff(): ?Webhook
    {
        $webhook = DB::transaction(fn (): ?Webhook => Webhook::withoutGlobalScopes()
            ->whereKey($this->webhookId)
            ->lockForUpdate()
            ->first());

        if ($webhook === null || $webhook->disabled_at === null || $webhook->disabled_reason !== $this->reason) {
            return null;
        }

        return $webhook;
    }
}
