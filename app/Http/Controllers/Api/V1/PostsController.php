<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Dto\Post\DraftData;
use App\Enums\PostStatus;
use App\Http\Controllers\Api\V1\Concerns\ResolvesWorkspacePost;
use App\Http\Controllers\Controller;
use App\Jobs\DeletePostTarget;
use App\Mcp\Schemas\PostInputSchema;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\User;
use App\Services\Analytics\AnalyticsReport;
use App\Services\Posts\DraftService;
use App\Services\Posts\PostNotEditableException;
use App\Services\Posts\PostReadiness;
use App\Services\Posts\PostStaleWriteException;
use App\Support\ApiCursor;
use App\Support\CursorPage;
use App\Support\PostFormatGuard;
use App\Support\PostListItem;
use App\Support\PostView;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Validation\Rule;

class PostsController extends Controller
{
    use ResolvesWorkspacePost;

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', Rule::enum(PostStatus::class)],
            'q' => ['nullable', 'string', 'max:200'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'cursor' => ['nullable', 'string'],
        ]);

        $paginator = Post::query()
            ->with(['author:id,name', 'targets', 'media'])
            ->when($validated['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($validated['q'] ?? null, fn ($query, $q) => $query->whereLike('base_text', "%{$q}%"))
            ->orderBy('id', 'desc')
            ->cursorPaginate($validated['per_page'] ?? 25, ['*'], 'cursor', ApiCursor::check($validated['cursor'] ?? null, ['id' => ApiCursor::UUID]))
            ->through(fn (Post $post): array => PostListItem::make($post));

        return response()->json(CursorPage::make($paginator));
    }

    public function show(string $id): JsonResponse
    {
        $model = $this->findPostOrFail($id);

        return response()->json(['post' => PostView::withReadiness($model->load(['targets.account', 'media']))]);
    }

    /**
     * Check whether a post can publish.
     *
     * Returns the same `readiness` block every single-post response carries:
     * `publishable`, post-level `issues` (`no_targets`), and `blocked` accounts
     * with their issue codes and a human-readable message.
     */
    public function check(string $id, PostReadiness $readiness): JsonResponse
    {
        $model = $this->findPostOrFail($id);

        return response()->json(['readiness' => $readiness->for($model)]);
    }

    public function metrics(string $id, AnalyticsReport $report): JsonResponse
    {
        $model = $this->findPostOrFail($id);

        return response()->json(['post_id' => $model->id, 'targets' => $report->postMetrics($model)]);
    }

    public function store(Request $request, DraftService $drafts): JsonResponse
    {
        $this->authorize('create', Post::class);

        $validated = $request->validate(PostInputSchema::rules());

        PostFormatGuard::ensureSupported($validated['targets'] ?? []);

        /** @var User $user */
        $user = $request->user();

        $post = $drafts->createDraftWithContent((string) Context::get('workspace_id'), $user, DraftData::fromArray($validated));

        return response()->json(['post' => PostView::withReadiness($post->fresh(['targets.account', 'media']))], 201);
    }

    public function update(Request $request, string $id, DraftService $drafts): JsonResponse
    {
        $model = $this->findPostOrFail($id);
        $this->authorize('update', $model);

        $validated = $request->validate([
            ...PostInputSchema::rules(),
            'expected_updated_at' => ['nullable', 'string'],
        ]);

        PostFormatGuard::ensureSupported($validated['targets'] ?? []);

        try {
            $updated = $drafts->updateDraft($model, DraftData::fromArray($validated));
        } catch (PostNotEditableException|PostStaleWriteException $e) {
            abort(409, $e->getMessage());
        }

        return response()->json(['post' => PostView::withReadiness($updated->fresh(['targets.account', 'media']))]);
    }

    public function destroy(string $id): JsonResponse
    {
        $model = $this->findPostOrFail($id);
        $this->authorize('delete', $model);

        $hadBeenPublished = in_array($model->status, [PostStatus::Published, PostStatus::Partial, PostStatus::Failed], true);

        $model->loadMissing('targets');

        if (! $hadBeenPublished) {
            $model->delete();

            return response()->json(['deleted' => true, 'remote' => false]);
        }

        $model->targets
            ->filter(fn (PostTarget $t): bool => $t->remote_id !== null)
            ->each(fn (PostTarget $t) => DeletePostTarget::dispatch($t));

        $model->forceFill(['status' => PostStatus::Deleted->value, 'deleted_at' => now()])->save();

        return response()->json(['deleted' => true, 'remote' => true, 'message' => 'Remote deletion queued for published targets.']);
    }
}
