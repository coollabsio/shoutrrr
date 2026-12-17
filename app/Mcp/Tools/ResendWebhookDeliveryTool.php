<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Exceptions\WebhookActionRefused;
use App\Mcp\Schemas\CommentOutputSchema;
use App\Mcp\Schemas\WebhookOutputSchema;
use App\Mcp\Tools\Concerns\ManagesWebhooks;
use App\Mcp\Tools\Concerns\WorkspaceTool;
use App\Mcp\Tools\Concerns\WritesWorkspace;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Services\Webhooks\WebhookManager;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Description('Send a delivery again to the webhook\'s URL: same body, same webhook-id. Returns the delivery (pending) with its previous result cleared; read it with get_webhook_delivery to see the new one. Tried once. Refused while the webhook is off or the delivery is still waiting to be sent. Needs confirm=true when the webhook no longer subscribes to the delivery\'s event (it may hold comment or message text): show the human the event and URL first.')]
#[IsOpenWorld]
#[IsDestructive(false)]
class ResendWebhookDeliveryTool extends WorkspaceTool
{
    use ManagesWebhooks;
    use WritesWorkspace;

    public function handle(Request $request, WebhookManager $webhooks): Response|ResponseFactory
    {
        if ($this->bindWorkspace($request) === null) {
            return Response::error(self::NOT_BOUND);
        }

        if ($denied = $this->requireWriteAccess($request)) {
            return $denied;
        }

        if ($denied = $this->authorize($request, 'viewAny', Webhook::class)) {
            return $denied;
        }

        return $this->idempotent($request, function () use ($request, $webhooks): array|Response {
            $validated = $request->validate(['webhook_id' => ['required', 'string'], 'delivery_id' => ['required', 'string'], 'confirm' => ['boolean']]);

            $webhook = $this->findWebhook($request);

            if (! $webhook instanceof Webhook) {
                return Response::error(self::WEBHOOK_NOT_FOUND);
            }

            if ($denied = $this->authorize($request, 'update', $webhook)) {
                return $denied;
            }

            $delivery = $webhooks->findDelivery($webhook, $validated['delivery_id']);

            if (! $delivery instanceof WebhookDelivery) {
                return Response::error(self::DELIVERY_NOT_FOUND);
            }

            try {
                $webhooks->assertCanResend($webhook, $delivery);
            } catch (WebhookActionRefused $e) {
                return Response::error($e->getMessage());
            }

            if ($webhooks->isOutsideSubscription($webhook, $delivery) && ($unconfirmed = $this->requireConfirmation($request, "This will send {$delivery->event->value} from this workspace to {$webhook->url}, although the webhook no longer subscribes to it.", reversible: true))) {
                return $unconfirmed;
            }

            return $this->queueSend(fn () => $webhooks->resend($delivery));
        });
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'webhook_id' => WebhookOutputSchema::webhookId($schema),
            'delivery_id' => $schema->string()->description('A delivery id from list_webhook_deliveries.')->required(),
            'confirm' => $schema->boolean()->description('Must be true when the webhook no longer subscribes to this delivery\'s event, once the human has approved.'),
            'idempotency_key' => CommentOutputSchema::idempotencyKey($schema),
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return ['delivery' => WebhookOutputSchema::delivery($schema)->required()];
    }
}
