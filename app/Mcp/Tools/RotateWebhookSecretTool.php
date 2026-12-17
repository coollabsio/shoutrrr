<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Schemas\WebhookOutputSchema;
use App\Mcp\Tools\Concerns\ManagesWebhooks;
use App\Mcp\Tools\Concerns\WorkspaceTool;
use App\Mcp\Tools\Concerns\WritesWorkspace;
use App\Models\Webhook;
use App\Services\Webhooks\WebhookManager;
use App\Support\WebhookView;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Description('Replace a webhook\'s signing secret and return the new one, once. The old secret keeps signing for 24 hours, and only one old secret is kept: rotating again drops the original at once, so do not repeat this call to recover a lost response unless the receiver can be given the new secret straight away. Requires confirm=true. This tool takes no idempotency_key because its result carries the secret.')]
#[IsDestructive(false)]
class RotateWebhookSecretTool extends WorkspaceTool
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

        $request->validate(['webhook_id' => ['required', 'string'], 'confirm' => ['boolean']]);

        $webhook = $this->findWebhook($request);

        if (! $webhook instanceof Webhook) {
            return Response::error(self::WEBHOOK_NOT_FOUND);
        }

        if ($denied = $this->authorize($request, 'update', $webhook)) {
            return $denied;
        }

        if ($unconfirmed = $this->requireConfirmation($request, "This will replace the signing secret for \"{$webhook->name}\". The old one stops working in 24 hours.")) {
            return $unconfirmed;
        }

        $secret = $webhooks->rotateSecret($webhook);

        return Response::structured(['webhook' => WebhookView::make($webhook), 'secret' => $secret]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'webhook_id' => WebhookOutputSchema::webhookId($schema),
            'confirm' => $schema->boolean()->description('Must be true to rotate the secret.'),
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'webhook' => WebhookOutputSchema::webhook($schema)->required(),
            'secret' => $schema->string()->required()->description('The new signing secret (whsec_...). Shown once: it cannot be retrieved again.'),
        ];
    }
}
