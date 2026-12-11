<?php

declare(strict_types=1);

namespace App\Services\Posts;

use App\Enums\Platform;
use App\Models\Post;

/**
 * Whether a post can publish right now, and why not. Wraps PublishPrecheck —
 * the same rules the publish dispatcher enforces — and adds the post-level
 * `no_targets` issue, so API and MCP clients see exactly what publishing,
 * scheduling, or queueing would refuse.
 */
class PostReadiness
{
    public function __construct(private readonly PublishPrecheck $precheck) {}

    /**
     * @return array{publishable: bool, issues: list<string>, blocked: list<array{connected_account_id: string, handle: string|null, platform: string, issues: list<string>, message: string}>}
     */
    public function for(Post $post): array
    {
        $post->loadMissing(['targets.account', 'targets.placements', 'media']);

        $issues = $post->targets->isEmpty() ? ['no_targets'] : [];

        $blocked = array_map(fn (array $target): array => [
            ...$target,
            'message' => $this->precheck->describe($target['issues'], Platform::from($target['platform'])),
        ], $this->precheck->blockingTargets($post));

        return [
            'publishable' => $issues === [] && $blocked === [],
            'issues' => $issues,
            'blocked' => $blocked,
        ];
    }

    /**
     * @throws PostNotPublishableException when the post has no targets or any target is blocked.
     */
    public function ensurePublishable(Post $post): void
    {
        $readiness = $this->for($post);

        if (! $readiness['publishable']) {
            throw new PostNotPublishableException($readiness);
        }
    }
}
