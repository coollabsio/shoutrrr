<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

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

#[Description('Delete an account set from the bound workspace. Does not affect posts that used the set.')]
#[IsDestructive]
class DeleteAccountSetTool extends WorkspaceTool
{
    use WritesWorkspace;

    public function handle(Request $request): Response|ResponseFactory
    {
        if ($this->bindWorkspace($request) === null) {
            return Response::error('This connection is not bound to a workspace. Reconnect and select a workspace.');
        }

        if ($denied = $this->requireWriteAccess($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'account_set_id' => ['required', 'string'],
        ]);

        $set = UuidKey::find(AccountSet::query(), $validated['account_set_id']);
        if ($set === null) {
            return Response::error('No account set with that id exists in this workspace.');
        }

        if ($denied = $this->authorize($request, 'delete', $set)) {
            return $denied;
        }

        $id = $set->id;
        $set->delete();

        return Response::structured(['deleted' => true, 'id' => $id]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'account_set_id' => $schema->string()->description('Id of the account set to delete.')->required(),
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'deleted' => $schema->boolean()->required(),
            'id' => $schema->string(),
        ];
    }
}
