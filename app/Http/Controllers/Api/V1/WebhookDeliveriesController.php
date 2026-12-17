<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\HandlesWebhookSends;
use App\Http\Controllers\Controller;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Services\Webhooks\WebhookManager;
use App\Support\WebhookDeliveryView;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A webhook's delivery log. Each delivery shows the result of its latest
 * attempt. Needs the same permission as the webhooks themselves.
 */
class WebhookDeliveriesController extends Controller
{
    use HandlesWebhookSends;

    public function __construct(private readonly WebhookManager $webhooks) {}

    /**
     * List a webhook's deliveries.
     *
     * Newest first, with the fields of `GET /webhooks/{id}/deliveries/{deliveryId}`
     * except `body` and `response_excerpt`. Delivered and failed ones are kept for
     * 30 days. `status` is `pending`, `delivered` or `failed`; a pending delivery
     * that was tried before has its next try in `next_attempt_at`.
     */
    public function index(Request $request, string $id): JsonResponse
    {
        $webhook = $this->findWebhookOrFail($id);
        $this->authorize('view', $webhook);

        return response()->json($this->webhooks->deliveries($webhook, $request->validate(WebhookManager::deliveryListRules())));
    }

    /**
     * Show a delivery.
     *
     * Includes the `body` that was sent and up to 1 KB of the receiver's
     * answer in `response_excerpt`.
     */
    public function show(string $id, string $deliveryId): JsonResponse
    {
        $webhook = $this->findWebhookOrFail($id);
        $this->authorize('view', $webhook);

        return response()->json(['delivery' => WebhookDeliveryView::make($this->findDeliveryOrFail($webhook, $deliveryId), withBody: true)]);
    }

    /**
     * Resend a delivery.
     *
     * Queues the same body with the same `webhook-id` and returns 202; read
     * the delivery to see the result. The previous result is cleared. It is
     * tried once. Returns 409 while the webhook is off or the delivery is
     * already waiting to be sent.
     */
    public function resend(Request $request, string $id, string $deliveryId): JsonResponse
    {
        $webhook = $this->findWebhookOrFail($id);
        $this->authorize('update', $webhook);
        $delivery = $this->findDeliveryOrFail($webhook, $deliveryId);

        $delivery = $this->queueSend($request, fn (): WebhookDelivery => $this->webhooks->resend($delivery));

        return response()->json(['delivery' => WebhookDeliveryView::make($delivery)], 202);
    }

    private function findWebhookOrFail(string $id): Webhook
    {
        // Before the lookup, so without the permission a wrong id looks the same as a right one.
        $this->authorize('viewAny', Webhook::class);

        return $this->webhooks->find($id) ?? abort(404, 'No webhook with that id exists in this workspace.');
    }

    private function findDeliveryOrFail(Webhook $webhook, string $id): WebhookDelivery
    {
        return $this->webhooks->findDelivery($webhook, $id) ?? abort(404, 'No delivery with that id exists for this webhook.');
    }
}
