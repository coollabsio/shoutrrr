<?php

declare(strict_types=1);

namespace App\Http\Controllers\Engagement;

use App\Enums\Platform;
use App\Enums\ReplyStatus;
use App\Http\Controllers\Controller;
use App\Http\Controllers\WorkspaceMentionController;
use App\Http\Requests\Engagement\RespondToReplyRequest;
use App\Models\ConnectedAccount;
use App\Models\Post;
use App\Models\PostTargetReply;
use App\Models\WorkspaceMention;
use App\Services\Engagement\EngagementActionFailed;
use App\Services\Engagement\EngagementInbox;
use App\Support\InstanceSettings;
use App\Support\ReplyListItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Pagination\LengthAwarePaginator;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class EngagementController extends Controller
{
    public function index(Request $request, InstanceSettings $settings, EngagementInbox $inbox): InertiaResponse
    {
        $filters = $this->filters($request);
        $apply = $inbox->filter($filters);

        $accounts = ConnectedAccount::query()->get(['id', 'handle', 'platform'])
            ->map(fn (ConnectedAccount $a): array => [
                'id' => $a->id,
                'handle' => $a->handle,
                'platform' => $a->platform->value,
            ])->all();

        // Posts with at least one live (inbound, unarchived) reply, plus a
        // running count, so the inbox can be filtered by which post drew them.
        // Qualify the columns: this closure runs inside whereHas/withCount joins
        // where `status`/`is_ours` also exist on posts and post_targets.
        $liveReplies = fn ($q) => $q
            ->where('post_target_replies.is_ours', false)
            ->where('post_target_replies.status', '!=', ReplyStatus::Archived->value);

        $posts = Post::query()
            ->whereHas('replies', $liveReplies)
            ->withCount(['replies as reply_count' => $liveReplies])
            ->orderByDesc('reply_count')
            ->limit(50)
            ->get()
            ->map(fn (Post $p): array => [
                'id' => $p->id,
                'excerpt' => $p->excerpt(),
                'count' => (int) $p->getAttribute('reply_count'),
            ])->all();

        return Inertia::render('engagement/index', [
            'replies' => Inertia::scroll(fn () => $inbox->conversations($apply, LengthAwarePaginator::resolveCurrentPage(), [
                'path' => $request->url(),
                'query' => $request->query(),
            ]))->defer(),
            'filters' => [...$filters, 'unread' => $filters['unread'] && ! $filters['archived']],
            'facets' => ['accounts' => $accounts, 'posts' => $posts],
            'engagementEnabled' => [
                'x' => $settings->engagementPollingEnabled(Platform::X),
                'bluesky' => $settings->engagementPollingEnabled(Platform::Bluesky),
                'linkedin' => $settings->engagementPollingEnabled(Platform::LinkedIn),
            ],
            // LinkedIn engagement is off by default until the operator declares
            // their app is approved for the restricted Community Management scope.
            // The UI uses this to keep LinkedIn out of the "temporarily disabled"
            // banner in that expected-off state.
            'linkedinCommunityManagementEnabled' => $settings->linkedinCommunityManagementEnabled(),
            // The reply box reuses the composer's @-mention picker, so it needs
            // the same saved-mention library the composer receives.
            'savedMentions' => WorkspaceMention::withoutGlobalScopes()
                ->where('workspace_id', $request->user()->current_workspace_id)
                ->orderBy('name')
                ->get()
                ->map(fn (WorkspaceMention $mention): array => WorkspaceMentionController::view($mention))
                ->all(),
        ]);
    }

    public function thread(PostTargetReply $reply, EngagementInbox $inbox): JsonResponse
    {
        return response()->json($inbox->thread($reply));
    }

    public function markRead(PostTargetReply $reply, EngagementInbox $inbox): Response
    {
        $inbox->markRead($reply);

        return response()->noContent();
    }

    public function markAllRead(Request $request, EngagementInbox $inbox): Response
    {
        $inbox->filter($this->filters($request))(PostTargetReply::query())
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        return response()->noContent();
    }

    public function archive(PostTargetReply $reply, EngagementInbox $inbox): Response
    {
        $inbox->archive($reply);

        return response()->noContent();
    }

    /**
     * @return array{account: string, platform: string, target: string, post: string, unread: bool, archived: bool}
     */
    private function filters(Request $request): array
    {
        return [
            'account' => $request->string('account')->toString(),
            'platform' => $request->string('platform')->toString(),
            'target' => $request->string('target')->toString(),
            'post' => $request->string('post')->toString(),
            'unread' => $request->boolean('unread'),
            'archived' => $request->boolean('archived'),
        ];
    }

    public function respond(RespondToReplyRequest $request, PostTargetReply $reply, EngagementInbox $inbox): JsonResponse
    {
        try {
            $ourRow = $inbox->respond($reply, (string) $request->validated('text'), array_values($request->validated('media', [])));
        } catch (EngagementActionFailed $e) {
            return $this->actionError($e);
        }

        return response()->json(['reply' => ReplyListItem::make($ourRow)], 201);
    }

    public function like(PostTargetReply $reply, EngagementInbox $inbox): JsonResponse
    {
        try {
            $inbox->like($reply);
        } catch (EngagementActionFailed $e) {
            return $this->actionError($e);
        }

        return response()->json(['is_liked' => true]);
    }

    public function unlike(PostTargetReply $reply, EngagementInbox $inbox): JsonResponse
    {
        try {
            $inbox->unlike($reply);
        } catch (EngagementActionFailed $e) {
            return $this->actionError($e);
        }

        return response()->json(['is_liked' => false]);
    }

    public function destroyReply(PostTargetReply $reply, EngagementInbox $inbox): Response|JsonResponse
    {
        try {
            $inbox->delete($reply);
        } catch (EngagementActionFailed $e) {
            return $this->actionError($e);
        }

        return response()->noContent();
    }

    /**
     * Report a failed reply action as JSON at the status mapped from the
     * connector outcome. The client reads `message` in `onHttpException`; never
     * returns 422 (see EngagementStatus::httpStatus).
     */
    private function actionError(EngagementActionFailed $e): JsonResponse
    {
        return response()->json([
            'status' => $e->status->value,
            'message' => $e->detail,
        ], $e->status->httpStatus());
    }
}
