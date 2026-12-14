<?php

declare(strict_types=1);

namespace App\Services\Webhooks;

use App\Enums\WebhookDeliveryStatus;
use App\Enums\WebhookEvent;
use App\Jobs\DeliverWebhook;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;
use Throwable;

/**
 * Turns one event into a delivery row and a queued job per webhook that wants
 * it. Call it outside a database transaction: on Postgres a failed insert would
 * spoil the caller's transaction even when the exception is swallowed.
 */
class WebhookDispatcher
{
    private const string ERROR_NOT_QUEUED = 'Could not be queued.';

    /**
     * @param  Closure(): array<string, mixed>  $data  The payload's `data`. Called only when a webhook wants the event.
     * @param  CarbonInterface|null  $itemCreatedAt  Webhooks added after this moment are skipped.
     */
    public function dispatch(WebhookEvent $event, string $workspaceId, Closure $data, ?CarbonInterface $itemCreatedAt = null): void
    {
        $webhooks = Webhook::withoutGlobalScopes()
            ->where('workspace_id', $workspaceId)
            ->whereNull('disabled_at')
            ->get()
            ->filter(fn (Webhook $webhook): bool => in_array($event->value, $webhook->events, true)
                && ($itemCreatedAt === null || ! $webhook->created_at?->greaterThan($itemCreatedAt)));

        if ($webhooks->isEmpty()) {
            return;
        }

        $payload = $data();

        foreach ($webhooks as $webhook) {
            // One webhook's fault must not cost the others their event.
            rescue(fn (): WebhookDelivery => $this->queue($webhook, $event, $payload));
        }
    }

    /**
     * Queue one delivery, whatever the webhook subscribes to. The body is encoded
     * here once; every attempt signs and sends these exact bytes.
     *
     * @param  array<string, mixed>  $data
     */
    public function queue(Webhook $webhook, WebhookEvent $event, array $data, bool $manual = false): WebhookDelivery
    {
        $runId = (string) Str::uuid();

        $delivery = WebhookDelivery::create([
            'webhook_id' => $webhook->id,
            'workspace_id' => $webhook->workspace_id,
            'run_id' => $runId,
            'event' => $event,
            'body' => json_encode([
                'type' => $event->value,
                'timestamp' => now()->toIso8601String(),
                'workspace_id' => $webhook->workspace_id,
                'data' => $data,
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR),
            'status' => WebhookDeliveryStatus::Pending,
            'attempts' => 0,
        ]);

        $job = new DeliverWebhook($delivery, $runId, $manual);

        try {
            Bus::dispatch($job);
        } catch (Throwable $e) {
            report($e);
            $job->giveUp(self::ERROR_NOT_QUEUED);
            $delivery->refresh();
        }

        return $delivery;
    }
}
