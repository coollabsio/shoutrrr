<?php

declare(strict_types=1);

namespace App\Services\Publishing;

use App\Enums\ErrorKind;
use App\Enums\PostTargetStatus;
use App\Jobs\PublishPostTarget;
use App\Models\Post;
use App\Models\PostTarget;
use App\Services\Posts\PublishPrecheck;
use Throwable;

class PublishDispatcher
{
    private const array TERMINAL = [
        PostTargetStatus::Published,
        PostTargetStatus::Skipped,
        PostTargetStatus::Deleting,
        PostTargetStatus::Deleted,
    ];

    public function __construct(
        private readonly PublishPrecheck $precheck,
        private readonly PostStatusRollup $rollup,
    ) {}

    /** Why a publish that would send nothing is refused. */
    public const string NOTHING_TO_SEND = 'Nothing is left to send: every account already has this post or was skipped. Retry a skipped account on its own.';

    /**
     * Whether a publish would send anything: some target is still to go, or failed.
     * Without one, a publish would only flip the post and report it finished again.
     */
    public function hasTargetsToSend(Post $post): bool
    {
        return $post->loadMissing('targets')->targets
            ->contains(fn (PostTarget $target): bool => ! in_array($target->status, self::TERMINAL, true));
    }

    /**
     * Fan out one publish job per non-terminal target, but first drop any target
     * the precheck would reject (empty, media-required, over-limit). Enforcing the
     * precheck HERE — the single choke point every publish path funnels through —
     * means a doomed target can never reach the platform API, whether it was
     * published from the composer, the API, the scheduler, or an MCP tool. The
     * interactive callers still precheck up front to return a 422 before flipping
     * the post to publishing; this is the backstop that covers the rest.
     */
    public function dispatchForPost(Post $post): void
    {
        $post->loadMissing(['targets.account', 'media']);

        $issuesByAccount = [];
        foreach ($this->precheck->blockingTargets($post) as $blocked) {
            $issuesByAccount[$blocked['connected_account_id']] = $blocked['issues'];
        }

        // Settle every target's status before the first push. A job that finishes
        // while another target still says `failed` would end the post too early.
        $queue = [];
        $resets = [];
        foreach ($post->targets as $target) {
            if (in_array($target->status, self::TERMINAL, true)) {
                continue;
            }

            $issues = $issuesByAccount[(string) $target->connected_account_id] ?? null;
            if ($issues !== null) {
                $this->markBlocked($target, $issues);

                continue;
            }

            if ($target->status === PostTargetStatus::Failed) {
                $resets[$target->id] = $target->resetForPublish();
            }

            $queue[] = $target;
        }

        if ($queue === []) {
            // No job will settle the post, so do it here.
            $this->rollup->recompute($post);

            return;
        }

        foreach ($queue as $index => $target) {
            try {
                PublishPostTarget::dispatch($target);
            } catch (Throwable $e) {
                // The database may be what failed, and the first fault is the one to show.
                rescue(fn () => $this->failUnqueued($post, array_slice($queue, $index), $resets));

                throw $e;
            }
        }
    }

    /**
     * Make targets that could not be queued failed, so that each can still be
     * retried and the post can settle: a `pending` one can't be retried, and no job
     * would ever finish it. A target that was failed before gets its old error back;
     * one that was never sent is told why. A target whose job already ran (inline,
     * on the sync queue) is left as that job left it.
     *
     * Then settle the post: jobs queued before the fault, or one that ran inline,
     * may have finished already, seeing these targets as still to come. Last, tell
     * the author about each target that was never sent, as a job does for a target
     * it fails; one put back as it was, or settled by its own job, is not news.
     *
     * @param  list<PostTarget>  $targets
     * @param  array<string, array<string, mixed>>  $resets
     */
    private function failUnqueued(Post $post, array $targets, array $resets): void
    {
        $neverSent = [];
        foreach ($targets as $target) {
            if (isset($resets[$target->id])) {
                $target->undoReset($resets[$target->id]);

                continue;
            }

            $failed = $target->undoReset([
                'status' => PostTargetStatus::Failed->value,
                'error_kind' => ErrorKind::ServerError->value,
                'error_message' => 'Could not be queued for publishing. Try again.',
                'next_attempt_at' => null,
            ]);

            if ($failed) {
                $neverSent[] = $target;
            }
        }

        $this->rollup->recompute($post);

        foreach ($neverSent as $target) {
            rescue(fn () => (new PublishPostTarget($target))->notifyFailed($target));
        }
    }

    /**
     * Record a precheck-blocked target as a terminal validation failure instead of
     * dispatching a job the connector would only reject at the platform API.
     *
     * @param  list<string>  $issues
     */
    private function markBlocked(PostTarget $target, array $issues): void
    {
        $target->forceFill([
            'status' => PostTargetStatus::Failed->value,
            'error_kind' => ErrorKind::Validation->value,
            'error_message' => $this->precheck->describe($issues, $target->platform),
            'next_attempt_at' => null,
        ])->save();
    }
}
