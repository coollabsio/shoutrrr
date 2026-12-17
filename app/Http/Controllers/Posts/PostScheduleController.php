<?php

declare(strict_types=1);

namespace App\Http\Controllers\Posts;

use App\Enums\PostStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Post\SchedulePostRequest;
use App\Models\Post;
use App\Services\Billing\WorkspaceSubscriptionGate;
use App\Services\Posts\PostNotPublishableException;
use App\Services\Posts\PostReadiness;
use App\Support\PostView;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;

class PostScheduleController extends Controller
{
    public function update(SchedulePostRequest $request, Post $post, WorkspaceSubscriptionGate $subscriptions, PostReadiness $readiness): JsonResponse|RedirectResponse
    {
        if (! $post->status->canBeScheduled()) {
            return $this->refuseUnschedulable($post);
        }

        $workspace = $post->workspace()->firstOrFail();

        if ($request->validated('scheduled_at') !== null && ! $subscriptions->canPublish($workspace)) {
            if ($request->headers->has('X-Inertia')) {
                return redirect()->route('billing.index');
            }

            return response()->json([
                'message' => 'Subscribe to publish this post.',
                'billing_url' => route('billing.index'),
            ], 402);
        }

        if ($request->validated('scheduled_at') !== null) {
            try {
                $readiness->ensurePublishable($post);
            } catch (PostNotPublishableException $e) {
                // 409, not 422: useHttp resolves undefined on a 422 and skips onHttpException.
                return response()->json($e->body(), 409);
            }
        }

        if (! $post->schedule($request->validated('scheduled_at'))) {
            return $this->refuseUnschedulable($post);
        }

        if ($request->headers->has('X-Inertia')) {
            return back();
        }

        return response()->json(['post' => PostView::make($post->fresh(['targets.account', 'media']))]);
    }

    /**
     * 409, not 422: useHttp resolves undefined on a 422 and skips onHttpException.
     */
    private function refuseUnschedulable(Post $post): JsonResponse
    {
        return response()->json([
            'message' => PostStatus::SCHEDULE_REFUSAL,
            'post' => PostView::make($post->fresh(['targets.account', 'media']) ?? $post),
        ], 409);
    }
}
