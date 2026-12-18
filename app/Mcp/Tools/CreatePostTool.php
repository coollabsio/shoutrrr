<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Dto\Post\DraftData;
use App\Mcp\Schemas\PostInputSchema;
use App\Mcp\Schemas\PostOutputSchema;
use App\Mcp\Tools\Concerns\WorkspaceTool;
use App\Mcp\Tools\Concerns\WritesWorkspace;
use App\Models\Post;
use App\Models\User;
use App\Services\Posts\DraftService;
use App\Support\PostFormatGuard;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Description('Create a new draft post in the bound workspace, with its text or thread segments, attached media and per-account overrides in one call. Destination kind is all (every connected account), set (an account set id), or account (a single connected account id). The result includes readiness: whether it can publish now and what blocks it.')]
#[IsDestructive(false)]
class CreatePostTool extends WorkspaceTool
{
    use WritesWorkspace;

    public function handle(Request $request, DraftService $drafts): Response|ResponseFactory
    {
        $workspaceId = $this->bindWorkspace($request);
        if ($workspaceId === null) {
            return Response::error('This connection is not bound to a workspace. Reconnect and select a workspace.');
        }

        if ($denied = $this->requireWriteAccess($request)) {
            return $denied;
        }

        return $this->idempotent($request, function () use ($request, $drafts, $workspaceId): array|Response {
            if ($denied = $this->authorize($request, 'create', Post::class)) {
                return $denied;
            }

            $validated = $request->validate(PostInputSchema::rules());

            PostFormatGuard::ensureSupported($validated['targets'] ?? []);

            /** @var User $user */
            $user = $request->user();

            $post = $drafts->createDraftWithContent($workspaceId, $user, DraftData::fromArray($validated));

            return $this->postPayload($post);
        });
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return PostInputSchema::properties($schema);
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return PostOutputSchema::properties($schema);
    }
}
