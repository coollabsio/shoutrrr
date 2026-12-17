<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\IdempotencyDisposition;
use App\Enums\PostStatus;
use App\Http\Controllers\Api\V1\Concerns\ResolvesWorkspacePost;
use App\Http\Controllers\Controller;
use App\Http\Middleware\IdempotentRequests;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\Workspace;
use App\Services\Billing\WorkspaceSubscriptionGate;
use App\Services\Posts\NextSlotResolver;
use App\Services\Posts\PostNotPublishableException;
use App\Services\Posts\PostReadiness;
use App\Services\Publishing\PublishDispatcher;
use App\Services\Publishing\TargetRetrier;
use App\Support\PostView;
use App\Support\UuidKey;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;

class PostActionsController extends Controller
{
    use ResolvesWorkspacePost;

    /**
     * Schedule or unschedule a post.
     *
     * Scheduling (a non-null `scheduled_at`) returns 402 when the workspace's
     * subscription does not allow publishing, and 422 with `issues`/`blocked`
     * when the post could not publish (see `GET /posts/{id}/check`).
     * Unscheduling (`scheduled_at: null`) is never refused for those reasons.
     * Returns 409 when the post was deleted, or is publishing or was sent (only
     * drafts, scheduled and missed posts can be scheduled).
     */
    public function schedule(Request $request, string $id, PostReadiness $readiness, WorkspaceSubscriptionGate $subscriptions): JsonResponse
    {
        $this->releaseKeyOnRefusal($request);

        $model = $this->findPostOrFail($id);
        $this->authorize('update', $model);

        if ($refusal = $this->refuseDeleted($model) ?? $this->refuseUnschedulable($model)) {
            return $refusal;
        }

        $validated = $request->validate([
            'scheduled_at' => ['nullable', 'date', 'after:now'],
        ], [
            'scheduled_at.after' => 'Choose a time in the future — a post cannot be scheduled in the past.',
        ]);

        if (($validated['scheduled_at'] ?? null) !== null) {
            if ($refusal = $this->refuseUnpublishable($model, $readiness, $subscriptions)) {
                return $refusal;
            }
        }

        if (! $model->schedule($validated['scheduled_at'] ?? null)) {
            return $this->refuseUnschedulable($model->fresh() ?? $model) ?? $this->refuseDeleted($model->forceFill(['status' => PostStatus::Deleted]));
        }

        return $this->stored($request, response()->json(['post' => PostView::withReadiness($model->fresh(['targets.account', 'media']))]));
    }

    /**
     * Queue a post into the next open posting slot.
     *
     * Returns 402 when the workspace's subscription does not allow publishing,
     * 409 when the post was deleted, or is publishing or was sent, and 422 with
     * `issues`/`blocked` when the post could not publish.
     */
    public function queue(Request $request, string $id, NextSlotResolver $resolver, PostReadiness $readiness, WorkspaceSubscriptionGate $subscriptions): JsonResponse
    {
        $this->releaseKeyOnRefusal($request);

        $model = $this->findPostOrFail($id);
        $this->authorize('update', $model);

        if ($refusal = $this->refuseDeleted($model) ?? $this->refuseUnschedulable($model)) {
            return $refusal;
        }

        if ($refusal = $this->refuseUnpublishable($model, $readiness, $subscriptions)) {
            return $refusal;
        }

        $workspace = Workspace::query()->whereKey(Context::get('workspace_id'))->firstOrFail();

        $slot = $resolver->resolve($workspace);

        if ($slot === null) {
            abort(422, 'No open posting slot available. Add posting-schedule slots first.');
        }

        if (! $model->schedule($slot)) {
            return $this->refuseUnschedulable($model->fresh() ?? $model) ?? $this->refuseDeleted($model->forceFill(['status' => PostStatus::Deleted]));
        }

        return $this->stored($request, response()->json(['post' => PostView::withReadiness($model->fresh(['targets.account', 'media']))]));
    }

    /**
     * Publish a post now.
     *
     * Returns 202 and publishes asynchronously; poll `GET /posts/{id}` for
     * per-target status. Returns 409 when the post is already publishing or
     * published, was deleted, or has nothing left to send (every target was
     * published or skipped; nothing is dispatched), 402 when the
     * workspace's subscription does not allow publishing, and 422 with
     * `issues`/`blocked` when the post could not publish.
     */
    public function publish(Request $request, string $id, PublishDispatcher $dispatcher, PostReadiness $readiness, WorkspaceSubscriptionGate $subscriptions): JsonResponse
    {
        $this->releaseKeyOnRefusal($request);

        $model = $this->findPostOrFail($id);
        $this->authorize('update', $model);

        if ($refusal = $this->refuseDeleted($model)) {
            return $refusal;
        }

        if (in_array($model->status, [PostStatus::Publishing, PostStatus::Published], true)) {
            return $this->refuseAlreadySent($model);
        }

        if ($model->targets()->exists() && ! $dispatcher->hasTargetsToSend($model)) {
            return response()->json([
                'message' => PublishDispatcher::NOTHING_TO_SEND,
                'post' => PostView::withReadiness($model->fresh(['targets.account', 'media']) ?? $model),
            ], 409);
        }

        if ($refusal = $this->refuseUnpublishable($model, $readiness, $subscriptions)) {
            return $refusal;
        }

        if (! $model->claimForPublishing()) {
            // Another call published or deleted it since it was read above; a deleted draft is gone for good.
            return $this->refuseDeleted($model->fresh() ?? $model->forceFill(['status' => PostStatus::Deleted])) ?? $this->refuseAlreadySent($model);
        }

        $dispatcher->dispatchForPost($model);

        return $this->stored($request, response()->json([
            'status' => 'queued',
            'message' => 'Publishing started. Poll GET /posts/{id} for per-target status.',
            'post' => PostView::withReadiness($model->fresh(['targets.account', 'media'])),
        ], 202));
    }

    /**
     * Retry one failed or skipped target.
     *
     * Returns 202 and publishes asynchronously. Returns 409 when the post was
     * deleted, and 422 when the target is neither failed nor skipped.
     */
    public function retry(Request $request, string $id, string $targetId, TargetRetrier $retrier): JsonResponse
    {
        $this->releaseKeyOnRefusal($request);

        $model = $this->findPostOrFail($id);
        $this->authorize('update', $model);

        if ($refusal = $this->refuseDeleted($model)) {
            return $refusal;
        }

        $postTarget = UuidKey::find(PostTarget::query()->where('post_id', $model->id), $targetId);

        if ($postTarget === null) {
            abort(404, 'No such target on that post.');
        }

        // The second check: another retry or a job got to it since it was read.
        if (! $postTarget->status->isRetryable() || ! $retrier->retry($model, $postTarget)) {
            abort(422, 'Only failed or skipped targets can be retried.');
        }

        return $this->stored($request, response()->json([
            'status' => 'queued',
            'post' => PostView::withReadiness($model->fresh(['targets.account', 'media'])),
        ], 202));
    }

    /**
     * A refusal (402, 409, 422) frees the Idempotency-Key, so a retry with the same
     * key runs again once the post is fixed. MCP tools behave the same way.
     */
    private function releaseKeyOnRefusal(Request $request): void
    {
        $request->attributes->set(IdempotentRequests::DISPOSITION, IdempotencyDisposition::Release);
    }

    /**
     * Keep a successful response under the Idempotency-Key, so a retry replays it.
     */
    private function stored(Request $request, JsonResponse $response): JsonResponse
    {
        $request->attributes->set(IdempotentRequests::DISPOSITION, IdempotencyDisposition::Store);

        return $response;
    }

    /**
     * The 409 response for a post that is already publishing or published.
     */
    private function refuseAlreadySent(Post $post): JsonResponse
    {
        return response()->json([
            'message' => 'This post is already publishing or published.',
            'post' => PostView::withReadiness($post->fresh(['targets.account', 'media']) ?? $post),
        ], 409);
    }

    /**
     * The 409 response for a deleted post, which must not be sent or turned back
     * into a draft; null for any other post.
     */
    private function refuseDeleted(Post $post): ?JsonResponse
    {
        if ($post->status !== PostStatus::Deleted) {
            return null;
        }

        return response()->json([
            'message' => 'This post was deleted.',
            'post' => PostView::withReadiness($post->fresh(['targets.account', 'media']) ?? $post),
        ], 409);
    }

    /**
     * The 409 response for a post that is publishing or was sent, which must not
     * go back into the pipeline or become a draft; null when it may be scheduled.
     */
    private function refuseUnschedulable(Post $post): ?JsonResponse
    {
        if ($post->status->canBeScheduled() || $post->status === PostStatus::Deleted) {
            return null;
        }

        return response()->json([
            'message' => PostStatus::SCHEDULE_REFUSAL,
            'post' => PostView::withReadiness($post->fresh(['targets.account', 'media']) ?? $post),
        ], 409);
    }

    /**
     * The 402 (subscription) or 422 (not publishable) response for a post that
     * must not be scheduled, queued, or published; null when it may proceed.
     */
    private function refuseUnpublishable(Post $post, PostReadiness $readiness, WorkspaceSubscriptionGate $subscriptions): ?JsonResponse
    {
        if (! $subscriptions->canPublish($post->workspace()->firstOrFail())) {
            return response()->json([
                'message' => 'Subscribe to publish this post.',
                'billing_url' => route('billing.index'),
            ], 402);
        }

        try {
            $readiness->ensurePublishable($post);
        } catch (PostNotPublishableException $e) {
            return response()->json($e->body(), 422);
        }

        return null;
    }
}
