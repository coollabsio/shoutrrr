<?php

declare(strict_types=1);

namespace App\Http\Controllers\Engagement;

use App\Enums\EngagementStatus;
use App\Enums\Platform;
use App\Enums\ReplyStatus;
use App\Http\Controllers\Controller;
use App\Http\Controllers\WorkspaceMentionController;
use App\Http\Requests\Engagement\RespondToReplyRequest;
use App\Models\ConnectedAccount;
use App\Models\Post;
use App\Models\PostTargetReply;
use App\Models\WorkspaceMention;
use App\Services\Engagement\CommentActions;
use App\Services\Engagement\CommentInbox;
use App\Support\InstanceSettings;
use App\Support\ReplyListItem;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Pagination\LengthAwarePaginator;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class EngagementController extends Controller
{
    public function __construct(private readonly CommentInbox $inbox) {}

    public function index(Request $request, InstanceSettings $settings): InertiaResponse
    {
        $account = $request->string('account')->toString();
        $platform = $request->string('platform')->toString();
        $target = $request->string('target')->toString();
        $post = $request->string('post')->toString();
        $unread = $request->boolean('unread');
        $archived = $request->boolean('archived');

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
            'replies' => Inertia::scroll(fn () => $this->conversationPaginator($request))->defer(),
            'filters' => [
                'account' => $account,
                'platform' => $platform,
                'target' => $target,
                'post' => $post,
                'unread' => $unread && ! $archived,
                'archived' => $archived,
            ],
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

    public function thread(PostTargetReply $reply): JsonResponse
    {
        $conversation = $this->inbox->thread($reply);

        // The shared read is pure; opening a thread in the web inbox reads it.
        PostTargetReply::query()
            ->whereIn('id', $conversation->where('is_ours', false)->where('read_at', null)->pluck('id'))
            ->update(['read_at' => now()]);

        $thread = $conversation
            ->map(fn (PostTargetReply $r): array => ReplyListItem::make($r))
            ->values()
            ->all();

        return response()->json([
            'post_excerpt' => $reply->target?->post?->excerpt(),
            'thread' => $thread,
        ]);
    }

    public function markRead(PostTargetReply $reply, CommentActions $actions): Response
    {
        $actions->markThreadRead($reply);

        return response()->noContent();
    }

    public function markAllRead(Request $request, CommentActions $actions): Response
    {
        $actions->markAllRead($this->inboxFilters($request));

        return response()->noContent();
    }

    public function archive(PostTargetReply $reply, CommentActions $actions): Response
    {
        $actions->archiveThread($reply);

        return response()->noContent();
    }

    /**
     * The inbox view the request's query string describes.
     *
     * @return array{account: string, platform: string, target: string, post: string, unread: bool, archived: bool}
     */
    private function inboxFilters(Request $request): array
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

    /**
     * @return LengthAwarePaginator<int, non-empty-array<string, mixed>>
     */
    private function conversationPaginator(Request $request): LengthAwarePaginator
    {
        $page = $this->inbox->threads($this->inboxFilters($request), LengthAwarePaginator::resolveCurrentPage(), 25);

        $items = collect($page->items())->map(fn (array $group): array => [
            ...ReplyListItem::make($group['reply']),
            'conversation_key' => $group['conversation_key'],
            'reply_count' => $group['reply_count'],
            'unread_count' => $group['unread_count'],
            'is_read' => $group['unread_count'] === 0,
        ]);

        return new LengthAwarePaginator(
            $items,
            $page->total(),
            $page->perPage(),
            $page->currentPage(),
            ['path' => $request->url(), 'query' => $request->query()],
        );
    }

    /**
     * A seam over the shared walk; EngagementThreadTest reaches it by
     * reflection to pin the once-per-collection index.
     *
     * @param  EloquentCollection<int, PostTargetReply>  $targetReplies
     */
    protected function baseReplyFor(PostTargetReply $reply, EloquentCollection $targetReplies): PostTargetReply
    {
        return $this->inbox->baseReplyFor($reply, $targetReplies);
    }

    public function respond(RespondToReplyRequest $request, PostTargetReply $reply, CommentActions $actions): JsonResponse
    {
        $result = $actions->reply(
            $reply,
            (string) $request->validated('text'),
            array_values($request->validated('media', [])),
        );

        if (! $result->isOk() || $result->row === null) {
            return $this->actionError($result->status, $result->message, 'Could not post the reply.');
        }

        return $this->respondedRow($result->row);
    }

    /**
     * Serialize our freshly-created outgoing reply for the client, which swaps
     * it in for the optimistic bubble. Eager-load the relations ReplyListItem
     * reads: `create()` leaves them unloaded, so without this the serializer
     * would lazy-load them one by one (or emit nulls under strict mode).
     */
    private function respondedRow(PostTargetReply $ourRow): JsonResponse
    {
        $ourRow->load(['target.post', 'target.account']);

        return response()->json(['reply' => ReplyListItem::make($ourRow)], 201);
    }

    public function like(PostTargetReply $reply, CommentActions $actions): JsonResponse
    {
        $result = $actions->like($reply);

        if (! $result->isOk()) {
            return $this->actionError($result->status, $result->message, 'Could not like this reply.');
        }

        return response()->json(['is_liked' => true]);
    }

    public function unlike(PostTargetReply $reply, CommentActions $actions): JsonResponse
    {
        $result = $actions->unlike($reply);

        if (! $result->isOk()) {
            return $this->actionError($result->status, $result->message, 'Could not remove the like.');
        }

        return response()->json(['is_liked' => false]);
    }

    public function destroyReply(PostTargetReply $reply, CommentActions $actions): Response|JsonResponse
    {
        abort_unless($reply->is_ours, 403);

        $result = $actions->deleteOurReply($reply);

        if (! $result->isOk()) {
            return $this->actionError($result->status, $result->message, 'Could not delete this reply.');
        }

        return response()->noContent();
    }

    /**
     * Report a failed reply action as JSON at the status mapped from the
     * connector outcome. The client reads `message` in `onHttpException`; never
     * returns 422 (see EngagementStatus::httpStatus).
     */
    private function actionError(EngagementStatus $status, ?string $message, string $fallback): JsonResponse
    {
        return response()->json([
            'status' => $status->value,
            'message' => $message ?? $fallback,
        ], $status->httpStatus());
    }
}
