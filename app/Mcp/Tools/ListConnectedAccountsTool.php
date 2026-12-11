<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\WorkspaceTool;
use App\Models\ConnectedAccount;
use App\Support\AccountLimits;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('List connected social accounts (X, Bluesky, LinkedIn, Facebook, Instagram, Threads, Discord) in the bound workspace with their connection status and effective publishing limits (text length, media count, video caps, supported formats).')]
#[IsReadOnly]
class ListConnectedAccountsTool extends WorkspaceTool
{
    public function handle(Request $request): Response|ResponseFactory
    {
        if ($this->bindWorkspace($request) === null) {
            return Response::error('This connection is not bound to a workspace. Reconnect and select a workspace.');
        }

        $accounts = ConnectedAccount::query()
            ->latest()
            ->get()
            ->map(fn (ConnectedAccount $account): array => [
                'id' => $account->id,
                'platform' => $account->platform->value,
                'platform_label' => $account->platform->label(),
                'handle' => $account->handle,
                'display_name' => $account->display_name,
                'status' => $account->status->value,
                'status_label' => $account->status->label(),
                'token_expires_at' => $account->token_expires_at?->toIso8601String(),
                'limits' => AccountLimits::for($account),
            ])
            ->values()
            ->all();

        return Response::structured(['accounts' => $accounts]);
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
        return [
            'accounts' => $schema->array()->items($schema->object([
                'id' => $schema->string(),
                'platform' => $schema->string(),
                'platform_label' => $schema->string(),
                'handle' => $schema->string()->nullable(),
                'display_name' => $schema->string()->nullable(),
                'status' => $schema->string(),
                'status_label' => $schema->string(),
                'token_expires_at' => $schema->string()->nullable(),
                'limits' => $schema->object()->description('Publishing limits for this account, platform defaults with account overrides applied.'),
            ]))->required(),
        ];
    }
}
