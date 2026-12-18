<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Schemas\CommentOutputSchema;
use App\Mcp\Schemas\WebhookOutputSchema;
use App\Mcp\Tools\Concerns\ManagesWebhooks;
use App\Mcp\Tools\Concerns\WorkspaceTool;
use App\Mcp\Tools\Concerns\WritesWorkspace;
use App\Models\Webhook;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Description('Delete a webhook and its delivery log. Nothing still waiting is sent. Irreversible. Requires confirm=true.')]
#[IsDestructive]
class DeleteWebhookTool extends WorkspaceTool
{
    use ManagesWebhooks;
    use WritesWorkspace;

    public function handle(Request $request): Response|ResponseFactory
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

        return $this->idempotent($request, function () use ($request): array|Response {
            $request->validate(['webhook_id' => ['required', 'string'], 'confirm' => ['boolean']]);

            $webhook = $this->findWebhook($request);

            if (! $webhook instanceof Webhook) {
                return Response::error(self::WEBHOOK_NOT_FOUND);
            }

            if ($denied = $this->authorize($request, 'delete', $webhook)) {
                return $denied;
            }

            if ($unconfirmed = $this->requireConfirmation($request, "This will delete the webhook \"{$webhook->name}\" and its delivery log.")) {
                return $unconfirmed;
            }

            $webhook->delete();

            return ['deleted' => true, 'id' => $webhook->id];
        });
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'webhook_id' => WebhookOutputSchema::webhookId($schema),
            'confirm' => $schema->boolean()->description('Must be true to delete the webhook.'),
            'idempotency_key' => CommentOutputSchema::idempotencyKey($schema),
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'deleted' => $schema->boolean()->required(),
            'id' => $schema->string()->required(),
        ];
    }
}
