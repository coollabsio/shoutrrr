<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\WorkspaceTool;
use App\Mcp\Tools\Concerns\WritesWorkspace;
use App\Models\Post;
use App\Models\User;
use App\Services\Posts\ShareService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Description('Create a share link for a post. Returns a public URL that can be shared without authentication.')]
#[IsDestructive(false)]
class CreateShareLinkTool extends WorkspaceTool
{
    use WritesWorkspace;

    public function handle(Request $request, ShareService $shares): Response|ResponseFactory
    {
        if ($this->bindWorkspace($request) === null) {
            return Response::error('This connection is not bound to a workspace. Reconnect and select a workspace.');
        }

        if ($denied = $this->requireWriteAccess($request)) {
            return $denied;
        }

        return $this->idempotent($request, function () use ($request, $shares): array|Response {
            $validated = $request->validate([
                'post_id' => ['required', 'string'],
                'expires_at' => ['nullable', 'date'],
            ]);

            $post = Post::query()->whereKey($validated['post_id'])->first();
            if ($post === null) {
                return Response::error('No post with that id exists in this workspace.');
            }

            if ($denied = $this->authorize($request, 'update', $post)) {
                return $denied;
            }

            /** @var User $user */
            $user = $request->user();

            $expiresAt = ($validated['expires_at'] ?? null) !== null
                ? CarbonImmutable::parse($validated['expires_at'])
                : null;

            [$share, $token] = $shares->mint($post, $user, $expiresAt);

            return [
                'id' => $share->id,
                'url' => $shares->url($token),
                'expires_at' => $share->expires_at?->toIso8601String(),
            ];
        });
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'post_id' => $schema->string()->description('Id of the post to share.')->required(),
            'expires_at' => $schema->string()->description('Optional ISO-8601 expiry date for the share link.'),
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
            'url' => $schema->string()->required()->description('Public preview link. Shown once; it cannot be retrieved again.'),
            'expires_at' => $schema->string()->nullable(),
        ];
    }
}
