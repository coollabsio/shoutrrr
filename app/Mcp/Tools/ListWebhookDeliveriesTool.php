<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Schemas\WebhookOutputSchema;
use App\Mcp\Tools\Concerns\ManagesWebhooks;
use App\Mcp\Tools\Concerns\WorkspaceTool;
use App\Models\Webhook;
use App\Services\Webhooks\WebhookManager;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('List a webhook\'s deliveries, newest first, without bodies (use get_webhook_delivery for one). Page with next_cursor. A pending delivery that was tried before has its next try in next_attempt_at.')]
#[IsReadOnly]
class ListWebhookDeliveriesTool extends WorkspaceTool
{
    use ManagesWebhooks;

    public function handle(Request $request, WebhookManager $webhooks): Response|ResponseFactory
    {
        if ($this->bindWorkspace($request) === null) {
            return Response::error(self::NOT_BOUND);
        }

        if ($denied = $this->authorize($request, 'viewAny', Webhook::class)) {
            return $denied;
        }

        $validated = $request->validate(['webhook_id' => ['required', 'string'], ...WebhookManager::deliveryListRules()]);

        $webhook = $this->findWebhook($request);

        if (! $webhook instanceof Webhook) {
            return Response::error(self::WEBHOOK_NOT_FOUND);
        }

        if ($denied = $this->authorize($request, 'view', $webhook)) {
            return $denied;
        }

        return Response::structured($webhooks->deliveries($webhook, $validated));
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'webhook_id' => WebhookOutputSchema::webhookId($schema),
            'status' => $schema->string()->enum(['pending', 'delivered', 'failed'])->description('Only deliveries with this status.'),
            'event' => $schema->string()->description('Only deliveries of this event, such as post.published.'),
            'limit' => $schema->integer()->description('Page size, 1 to 100. Defaults to 25.'),
            'cursor' => $schema->string()->description('The next_cursor of the previous page.'),
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'data' => $schema->array()->items(WebhookOutputSchema::delivery($schema))->required(),
            'next_cursor' => $schema->string()->nullable()->required(),
            'has_more' => $schema->boolean()->required(),
        ];
    }
}
