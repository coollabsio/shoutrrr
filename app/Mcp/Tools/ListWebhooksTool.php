<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Schemas\WebhookOutputSchema;
use App\Mcp\Tools\Concerns\ManagesWebhooks;
use App\Mcp\Tools\Concerns\WorkspaceTool;
use App\Models\Webhook;
use App\Services\Webhooks\WebhookManager;
use App\Support\WebhookView;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('List the workspace\'s webhooks, newest first, all in one page. Needs the permission to manage workspace settings. Never includes signing secrets.')]
#[IsReadOnly]
class ListWebhooksTool extends WorkspaceTool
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

        return Response::structured([
            'webhooks' => $webhooks->list()->map(fn (Webhook $webhook): array => WebhookView::make($webhook))->values()->all(),
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return ['webhooks' => $schema->array()->items(WebhookOutputSchema::webhook($schema))->required()];
    }
}
