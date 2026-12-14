<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\HandlesWebhookSends;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Services\Webhooks\WebhookManager;
use App\Support\WebhookDeliveryView;
use App\Support\WebhookView;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;

/**
 * The workspace's webhooks. Every endpoint, reads included, needs a key whose
 * owner may manage the workspace's settings: URLs often contain secrets.
 */
class WebhooksController extends Controller
{
    use HandlesWebhookSends;

    public function __construct(private readonly WebhookManager $webhooks) {}

    /**
     * List webhooks.
     *
     * All of them in one page, newest first: a workspace can have up to 10.
     * `status` is `working`, `failing` or `off`. `created_by.is_member` is
     * false when the person who added it has left the workspace.
     */
    public function index(): JsonResponse
    {
        $this->authorize('viewAny', Webhook::class);

        return response()->json([
            'data' => $this->webhooks->list()->map(fn (Webhook $webhook): array => WebhookView::make($webhook))->values()->all(),
        ]);
    }

    /**
     * Show a webhook.
     */
    public function show(string $id): JsonResponse
    {
        $webhook = $this->findOrFail($id);
        $this->authorize('view', $webhook);

        return response()->json(['webhook' => WebhookView::make($webhook)]);
    }

    /**
     * Add a webhook.
     *
     * Returns 201 with the webhook and its signing `secret`. The secret is not
     * shown again, so store it now. `Idempotency-Key` is ignored here, because
     * a stored response would contain the secret. The URL must use https and
     * lead to a public address.
     *
     * The introduction of this document, under "Webhooks", says what each event
     * carries, how to check the signature, and when we retry, give up and turn a
     * webhook off.
     */
    public function store(Request $request): JsonResponse
    {
        $this->authorize('create', Webhook::class);
        $validated = $request->validate(WebhookManager::rules(creating: true));

        /** @var User $user */
        $user = $request->user();

        [$webhook, $secret] = $this->webhooks->create((string) Context::get('workspace_id'), $user, $validated);

        return response()->json(['webhook' => WebhookView::make($webhook), 'secret' => $secret], 201);
    }

    /**
     * Update a webhook.
     *
     * Only the fields you send change. Turning a webhook off drops the
     * deliveries that were waiting; they are not sent when you turn it on
     * again. After a new URL, waiting deliveries go to that URL.
     */
    public function update(Request $request, string $id): JsonResponse
    {
        $webhook = $this->findOrFail($id);
        $this->authorize('update', $webhook);
        $validated = $request->validate(WebhookManager::rules(creating: false));

        return response()->json(['webhook' => WebhookView::make($this->webhooks->update($webhook, $validated))]);
    }

    /**
     * Delete a webhook.
     *
     * Its delivery log is deleted too, and nothing still waiting is sent.
     */
    public function destroy(string $id): JsonResponse
    {
        $webhook = $this->findOrFail($id);
        $this->authorize('delete', $webhook);

        $webhook->delete();

        return response()->json(['deleted' => true, 'id' => $webhook->id]);
    }

    /**
     * Rotate a webhook's secret.
     *
     * Returns the new signing `secret`, which is not shown again. For 24 hours
     * every request is signed with both the new and the old secret. Only one
     * old secret is kept: rotating again drops the original at once. So if you
     * lost this response, don't just repeat the request. Rotate again only when
     * you can give your receiver the new secret straight away.
     * `Idempotency-Key` is ignored here, because a stored response would
     * contain the secret.
     */
    public function rotateSecret(string $id): JsonResponse
    {
        $webhook = $this->findOrFail($id);
        $this->authorize('update', $webhook);

        $secret = $this->webhooks->rotateSecret($webhook);

        return response()->json(['webhook' => WebhookView::make($webhook), 'secret' => $secret]);
    }

    /**
     * Send a test event.
     *
     * Queues one `webhook.test` delivery, whatever the webhook subscribes to,
     * and returns 202 with it; read the delivery to see the result. It is
     * tried once. Returns 409 while the webhook is off or an earlier test is
     * still waiting to be sent.
     */
    public function test(Request $request, string $id): JsonResponse
    {
        $webhook = $this->findOrFail($id);
        $this->authorize('update', $webhook);

        $delivery = $this->queueSend($request, fn (): WebhookDelivery => $this->webhooks->sendTest($webhook));

        return response()->json(['delivery' => WebhookDeliveryView::make($delivery)], 202);
    }

    private function findOrFail(string $id): Webhook
    {
        // Before the lookup, so without the permission a wrong id looks the same as a right one.
        $this->authorize('viewAny', Webhook::class);

        return $this->webhooks->find($id) ?? abort(404, 'No webhook with that id exists in this workspace.');
    }
}
