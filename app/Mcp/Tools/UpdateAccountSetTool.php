<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\ManagesAccountSets;
use App\Mcp\Tools\Concerns\WorkspaceTool;
use App\Mcp\Tools\Concerns\WritesWorkspace;
use App\Models\AccountSet;
use App\Support\UuidKey;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Description('Update the name and/or member accounts of an account set in the bound workspace.')]
#[IsIdempotent]
#[IsDestructive(false)]
class UpdateAccountSetTool extends WorkspaceTool
{
    use ManagesAccountSets;
    use WritesWorkspace;

    public function handle(Request $request): Response|ResponseFactory
    {
        if ($this->bindWorkspace($request) === null) {
            return Response::error('This connection is not bound to a workspace. Reconnect and select a workspace.');
        }

        if ($denied = $this->requireWriteAccess($request)) {
            return $denied;
        }

        return $this->idempotent($request, function () use ($request): array|Response {
            $validated = $request->validate([
                'account_set_id' => ['required', 'string'],
                'name' => ['required', 'string', 'max:255'],
                'connected_account_ids' => ['array'],
                'connected_account_ids.*' => ['required', 'uuid'],
            ]);

            $set = UuidKey::find(AccountSet::query(), $validated['account_set_id']);
            if ($set === null) {
                return Response::error('No account set with that id exists in this workspace.');
            }

            if ($denied = $this->authorize($request, 'update', $set)) {
                return $denied;
            }

            $set->update(['name' => $validated['name']]);
            $set->accounts()->sync($this->scopedAccountIds($set->workspace_id, $validated['connected_account_ids'] ?? []));

            return $this->view($set->fresh());
        });
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'account_set_id' => $schema->string()->description('Id of the account set to update.')->required(),
            'name' => $schema->string()->description('New account set name.')->required(),
            'connected_account_ids' => $schema->array()->description('Connected account ids to include (replaces existing members).'),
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
