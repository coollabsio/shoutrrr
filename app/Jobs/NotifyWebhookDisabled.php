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
 * turned off. WebhookHealth queues it with the switch-off, and a failed send is
 * tried again.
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

        // The notice links to the webhooks page, so a creator who can no longer open it isn't told.
        $creator = $webhook->created_by_user_id === null ? null : User::query()->find($webhook->created_by_user_id);
        $creatorCanManage = $creator?->hasAllPermissions(['workspace.settings.manage'], $workspace->id) ?? false;
        $recipientIds = array_unique(array_filter([
            $workspace->owner_id,
            $creatorCanManage ? $webhook->created_by_user_id : null,
        ]));

        $recipients = User::query()->whereKey($recipientIds)->get();
        $notice = new WebhookDisabledNotification($workspace->id, $webhook->name, $this->reason);

        if (! self::queueSharesTransaction()) {
            Notification::send($recipients, $notice);

            return;
        }

        // One job per recipient and channel is queued; in one transaction a retry never queues a second copy.
        DB::transaction(fn () => Notification::send($recipients, $notice->beforeCommit()));
    }

    /**
     * Whether the queue writes its jobs through the database connection the app
     * writes through. Then the switch-off queues this job in its own transaction,
     * and it is kept exactly when the switch-off is. Any other queue takes it after
     * the commit, so a worker never reads the webhook before it is off; if that
     * queue then refuses it, the fault goes up to the caller, which reports it.
     * On such a queue the notices are queued one by one, so a retry after only
     * some were queued can tell someone twice.
     */
    public static function queueSharesTransaction(): bool
    {
        $queue = config()->array('queue.connections.'.config()->string('queue.default'));

        return ($queue['driver'] ?? null) === 'database'
            && in_array($queue['connection'] ?? null, [null, DB::getDefaultConnection()], true);
    }

    /**
     * The webhook while it is still off for this reason: someone may have turned
     * it back on, or off by hand, since.
     */
    private function stillOff(): ?Webhook
    {
        $webhook = Webhook::withoutGlobalScopes()->whereKey($this->webhookId)->first();

        if ($webhook === null || $webhook->disabled_at === null || $webhook->disabled_reason !== $this->reason) {
            return null;
        }

        return $webhook;
    }
}
