<?php

declare(strict_types=1);

namespace App\Http\Controllers\Posts;

use App\Enums\PostStatus;
use App\Http\Controllers\Controller;
use App\Models\Post;
use App\Services\Billing\WorkspaceSubscriptionGate;
use App\Services\Posts\PublishPrecheck;
use App\Services\Publishing\PublishDispatcher;
use App\Support\PostView;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PublishController extends Controller
{
    /**
     * Statuses a publish must not start from: sending one of these again would
     * post twice, or bring back a post that was deleted.
     */
    private const array ALREADY_SENT = [PostStatus::Publishing, PostStatus::Published, PostStatus::Deleted];

    public function store(
        Request $request,
        Post $post,
        PublishDispatcher $dispatcher,
        WorkspaceSubscriptionGate $subscriptions,
        PublishPrecheck $precheck,
    ): JsonResponse {
        abort_unless($request->user()->can('update', $post), 403);

        if (in_array($post->status, self::ALREADY_SENT, true)) {
            return $this->alreadySent($post);
        }

        $workspace = $post->workspace()->firstOrFail();

        if ($post->loadMissing('targets')->targets->isEmpty()) {
            return response()->json([
                'message' => 'Select at least one account to publish.',
            ], 409);
        }

        if (! $subscriptions->canPublish($workspace)) {
            return response()->json([
                'message' => 'Subscribe to publish this post.',
                'billing_url' => route('billing.index'),
            ], 402);
        }

        $blocked = $precheck->blockingTargets($post->loadMissing(['targets.account', 'media']));
        if ($blocked !== []) {
            return response()->json([
                'message' => "Some accounts can't be published yet.",
                'blocked' => $blocked,
            ], 409);
        }

        if (! $this->claim($post)) {
            return $this->alreadySent($post);
        }

        $dispatcher->dispatchForPost($post);

        return response()->json(['post' => PostView::make($post->fresh(['targets.account', 'media']))]);
    }

    /**
     * Flip the post to `publishing` only while it is still in a status a publish
     * may start from, so of two clicks or two tabs only one sends it.
     */
    private function claim(Post $post): bool
    {
        return Post::withoutGlobalScopes()
            ->whereKey($post->getKey())
            ->whereNotIn('status', array_map(fn (PostStatus $status): string => $status->value, self::ALREADY_SENT))
            ->update(['status' => PostStatus::Publishing->value]) === 1;
    }

    private function alreadySent(Post $post): JsonResponse
    {
        $current = $post->fresh(['targets.account', 'media']);

        abort_if($current === null || $current->status === PostStatus::Deleted, 404);

        return response()->json([
            'message' => 'This post is already publishing or published.',
            'post' => PostView::make($current),
        ], 409);
    }
}
