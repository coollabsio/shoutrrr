<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\ManagesAccountSets;
use App\Mcp\Tools\Concerns\WorkspaceTool;
use App\Mcp\Tools\Concerns\WritesWorkspace;
use App\Models\AccountSet;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Description('Create a named account set (a reusable group of connected accounts) in the bound workspace.')]
#[IsDestructive(false)]
class CreateAccountSetTool extends WorkspaceTool
{
    use ManagesAccountSets;
    use WritesWorkspace;

    public function handle(Request $request): Response|ResponseFactory
    {
        $workspaceId = $this->bindWorkspace($request);
        if ($workspaceId === null) {
            return Response::error('This connection is not bound to a workspace. Reconnect and select a workspace.');
        }

        if ($denied = $this->requireWriteAccess($request)) {
            return $denied;
        }

        return $this->idempotent($request, function () use ($request, $workspaceId): array|Response {
            if ($denied = $this->authorize($request, 'create', AccountSet::class)) {
                return $denied;
            }

            $validated = $request->validate([
                'name' => ['required', 'string', 'max:255'],
                'connected_account_ids' => ['array'],
                'connected_account_ids.*' => ['required', 'uuid'],
            ]);

            $set = AccountSet::create(['workspace_id' => $workspaceId, 'name' => $validated['name']]);
            $set->accounts()->sync($this->scopedAccountIds($workspaceId, $validated['connected_account_ids'] ?? []));

            return $this->view($set);
        });
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->description('Account set name.')->required(),
            'connected_account_ids' => $schema->array()->description('Connected account ids to include.'),
            'idempotency_key' => $schema->string()->description('Optional. Reuse the same key to safely retry this call; a repeat returns the original result instead of acting twice. Keys last 24 hours.'),
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->string()->required(),
            'name' => $schema->string(),
            'connected_account_ids' => $schema->array()->items($schema->string()),
        ];
    }
}
