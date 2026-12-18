<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\WorkspaceTool;
use App\Models\AccountSet;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('List saved account sets (named groups of connected accounts) in the bound workspace.')]
#[IsReadOnly]
class ListAccountSetsTool extends WorkspaceTool
{
    public function handle(Request $request): Response|ResponseFactory
    {
        if ($this->bindWorkspace($request) === null) {
            return Response::error('This connection is not bound to a workspace. Reconnect and select a workspace.');
        }

        $sets = AccountSet::query()
            ->with('accounts:id')
            ->latest()
            ->get()
            ->map(fn (AccountSet $set): array => [
                'id' => $set->id,
                'name' => $set->name,
                'connected_account_ids' => $set->accounts->pluck('id')->all(),
            ])
            ->values()
            ->all();

        return Response::structured(['account_sets' => $sets]);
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
            'account_sets' => $schema->array()->items($schema->object([
                'id' => $schema->string(),
                'name' => $schema->string(),
                'connected_account_ids' => $schema->array()->items($schema->string()),
            ]))->required(),
        ];
    }
}
