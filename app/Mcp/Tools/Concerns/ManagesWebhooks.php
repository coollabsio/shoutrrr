<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Concerns;

use App\Exceptions\WebhookActionRefused;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Services\Webhooks\WebhookManager;
use App\Support\WebhookDeliveryView;
use Closure;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;

/**
 * Shared plumbing for the webhook tools. Every one of them needs the permission
 * to manage workspace settings, checked before anything is looked up so that
 * without it a wrong id looks the same as a right one.
 *
 * @mixin WorkspaceTool
 */
trait ManagesWebhooks
{
    protected const string NOT_BOUND = 'This connection is not bound to a workspace. Reconnect and select a workspace.';

    protected const string WEBHOOK_NOT_FOUND = 'No webhook with that id exists in this workspace.';

    protected const string DELIVERY_NOT_FOUND = 'No delivery with that id exists for this webhook.';

    /**
     * Call after bindWorkspace(): the lookup fails closed without it.
     */
    protected function findWebhook(Request $request): ?Webhook
    {
        $id = $request->get('webhook_id');

        return is_string($id) ? app(WebhookManager::class)->find($id) : null;
    }

    /**
     * The sentence a human approves before a webhook may send: what, from where, to whom.
     *
     * @param  list<string>  $events
     */
    protected function destination(array $events, string $url): string
    {
        return 'This will send '.implode(', ', $events)." from this workspace to {$url}.";
    }

    /**
     * Queue a send, turning a refusal into a tool error. The result is kept for
     * the idempotency key only once something was queued: a refusal, or a send
     * the queue turned away, sent nothing, so the same call can be tried again.
     *
     * @param  Closure(): WebhookDelivery  $send
     * @return array{delivery: array<string, mixed>}|Response
     */
    protected function queueSend(Closure $send): array|Response
    {
        try {
            $delivery = $send();
        } catch (WebhookActionRefused $e) {
            return Response::error($e->getMessage());
        }

        if ($delivery->wasNotQueued()) {
            return Response::error("The delivery {$delivery->id} could not be queued, so nothing was sent. Try again in a moment.");
        }

        return ['delivery' => WebhookDeliveryView::make($delivery)];
    }
}
