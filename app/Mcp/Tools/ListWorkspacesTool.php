<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\WorkspaceTool;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('List the workspace this connection is bound to plus the user\'s other workspaces. Reconnect to operate on a different workspace.')]
#[IsReadOnly]
class ListWorkspacesTool extends WorkspaceTool
{
    public function handle(Request $request): Response|ResponseFactory
    {
        $boundId = $this->bindWorkspace($request);
        /** @var User $user */
        $user = $request->user();

        $workspaces = $user
            ->workspaceMemberships()->with('workspace')->get()
            ->pluck('workspace')->filter()->values()
            ->map(fn ($ws): array => [
                'id' => $ws->id,
                'name' => $ws->name,
                'bound' => $ws->id === $boundId,
            ])
            ->all();

        return Response::structured([
            'bound_workspace_id' => $boundId,
            'workspaces' => $workspaces,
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
        return [
            'bound_workspace_id' => $schema->string()->nullable()->description('The workspace this connection acts on.'),
            'workspaces' => $schema->array()->items($schema->object([
                'id' => $schema->string(),
                'name' => $schema->string(),
                'bound' => $schema->boolean(),
            ])),
        ];
    }
}
