<?php

declare(strict_types=1);

namespace App\Services\Posts;

use App\Enums\Platform;
use App\Enums\PostStatus;
use App\Models\Post;
use App\Services\Publishing\PublishDispatcher;

/**
 * Whether a post can publish right now, and why not. Wraps PublishPrecheck —
 * the same rules the publish dispatcher enforces — and adds post-level issues,
 * so API and MCP clients see exactly what publishing, scheduling, or queueing
 * would refuse:
 *
 * - `no_targets`: no account is selected.
 * - `publishing`, `published`, `deleted`: the post is past the point of publishing.
 * - `nothing_to_send`: every account already has the post or was skipped.
 */
class PostReadiness
{
    public function __construct(
        private readonly PublishPrecheck $precheck,
        private readonly PublishDispatcher $dispatcher,
    ) {}

    /**
     * @return array{publishable: bool, issues: list<string>, blocked: list<array{connected_account_id: string, handle: string|null, platform: string, issues: list<string>, message: string}>}
     */
    public function for(Post $post): array
    {
        $post->loadMissing(['targets.account', 'targets.placements', 'media']);

        $issues = $this->postIssues($post);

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
     * Why the post as a whole can't publish, before any account is looked at.
     *
     * @return list<string>
     */
    private function postIssues(Post $post): array
    {
        return match (true) {
            $post->status === PostStatus::Publishing => ['publishing'],
            $post->status === PostStatus::Published => ['published'],
            $post->status === PostStatus::Deleted => ['deleted'],
            $post->targets->isEmpty() => ['no_targets'],
            ! $this->dispatcher->hasTargetsToSend($post) => ['nothing_to_send'],
            default => [],
        };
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
