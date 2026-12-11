<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\WorkspaceTool;
use App\Mcp\Tools\Concerns\WritesWorkspace;
use App\Models\Post;
use App\Models\User;
use App\Services\Posts\DraftService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;

#[Description('Create a new draft post in the bound workspace. Destination kind is all (every connected account), set (an account set id), or account (a single connected account id).')]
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

            $validated = $request->validate([
                'base_text' => ['present', 'nullable', 'string'],
                'segments' => ['array'],
                'segments.*' => ['string'],
                'mentions' => ['array'],
                'mentions.*.id' => ['required', 'string'],
                'mentions.*.label' => ['required', 'string'],
                'mentions.*.handles' => ['array'],
                'mentions.*.handles.x' => ['nullable', 'string'],
                'mentions.*.handles.bluesky' => ['nullable', 'string'],
                'mentions.*.handles.linkedin' => ['nullable', 'string'],
                'mentions.*.handles.linkedin_urn' => ['nullable', 'string', 'max:255'],
                'destination' => ['required', 'array'],
                'destination.kind' => ['required', Rule::in(['all', 'set', 'account'])],
                'destination.id' => ['nullable', 'string', 'required_if:destination.kind,set,account'],
            ]);

            /** @var User $user */
            $user = $request->user();

            $segments = isset($validated['segments']) && $validated['segments'] !== []
                ? array_values($validated['segments'])
                : [(string) ($validated['base_text'] ?? '')];

            $post = $drafts->createDraft(
                $workspaceId,
                $user,
                $validated['destination'],
                $segments,
                $validated['mentions'] ?? [],
            );

            return $this->postPayload($post);
        });
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'base_text' => $schema->string()->description('The post body text. Use {{mention:id}} tokens for platform-specific mentions.'),
            'mentions' => $schema->array()->description('Mention placeholders with per-platform handles.'),
            'destination' => $schema->object([
                'kind' => $schema->string()->enum(['all', 'set', 'account'])->required(),
                'id' => $schema->string()->description('Account set id (kind=set) or connected account id (kind=account).'),
            ])->description('Where to post.')->required(),
            'idempotency_key' => $schema->string()->description('Optional. Reuse the same key to safely retry this call; a repeat returns the original result instead of acting twice. Keys last 24 hours.'),
        ];
    }
}
