<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Schemas\CommentOutputSchema;
use App\Mcp\Schemas\WebhookOutputSchema;
use App\Mcp\Tools\Concerns\ManagesWebhooks;
use App\Mcp\Tools\Concerns\WorkspaceTool;
use App\Mcp\Tools\Concerns\WritesWorkspace;
use App\Models\Webhook;
use App\Services\Webhooks\WebhookManager;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Description('Send a webhook.test event to the webhook\'s URL, whatever it subscribes to, and return its delivery (pending). Read it with get_webhook_delivery to see the result. Tried once. Refused while the webhook is off or an earlier test is still waiting.')]
#[IsOpenWorld]
#[IsDestructive(false)]
class TestWebhookTool extends WorkspaceTool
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
            $request->validate(['webhook_id' => ['required', 'string']]);

            $webhook = $this->findWebhook($request);

            if (! $webhook instanceof Webhook) {
                return Response::error(self::WEBHOOK_NOT_FOUND);
            }

            if ($denied = $this->authorize($request, 'update', $webhook)) {
                return $denied;
            }

            return $this->queueSend(fn () => $webhooks->sendTest($webhook));
        });
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'webhook_id' => WebhookOutputSchema::webhookId($schema),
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
