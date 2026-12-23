<?php

declare(strict_types=1);

namespace App\Services\Sync;

use App\Dto\Post\DraftData;
use App\Dto\Post\TikTokPostOptions;
use App\Enums\ConnectedAccountStatus;
use App\Enums\Platform;
use App\Enums\PostOrigin;
use App\Enums\PostStatus;
use App\Enums\TikTokPostMode;
use App\Models\ConnectedAccount;
use App\Models\Post;
use App\Models\PostMedia;
use App\Models\PostTarget;
use App\Models\SyncPipeline;
use App\Services\Posts\DraftService;
use App\Services\Posts\PostDuplicator;
use App\Services\Publishing\PublishDispatcher;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

class SyncFanOutService
{
    public function __construct(
        private readonly PostDuplicator $duplicator,
        private readonly DraftService $drafts,
        private readonly PublishDispatcher $dispatcher,
    ) {}

    /**
     * Fan a just-published source target out to every enabled pipeline whose
     * source is that account. Idempotent per (source post, pipeline).
     */
    public function fanOut(PostTarget $sourceTarget): void
    {
        if (! config('sync.enabled')) {
            return;
        }

        $source = Post::withoutGlobalScopes()->find($sourceTarget->post_id);
        if ($source === null || $source->origin === PostOrigin::Sync || $source->skip_sync) {
            return;
        }

        $pipelines = SyncPipeline::withoutGlobalScopes()
            ->where('enabled', true)
            ->where('source_connected_account_id', $sourceTarget->connected_account_id)
            ->get();

        foreach ($pipelines as $pipeline) {
            $this->createSyncedPost($source, $pipeline);
        }
    }

    private function createSyncedPost(Post $source, SyncPipeline $pipeline): void
    {
        $alreadyTargeted = PostTarget::withoutGlobalScopes()
            ->where('post_id', $source->id)
            ->pluck('connected_account_id')
            ->all();

        $destinationIds = ConnectedAccount::withoutGlobalScopes()
            ->whereIn('id', $pipeline->destinations()->pluck('connected_accounts.id')->all())
            ->whereNotIn('id', $alreadyTargeted)
            ->enabled()
            ->where('status', ConnectedAccountStatus::Active->value)
            ->pluck('id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->values()
            ->all();

        if ($destinationIds === []) {
            return;
        }

        // Claim the (source, pipeline) pair first so the unique index guards the
        // race between the immediate event and the reconcile backstop. Inside a
        // caller's transaction the insert runs in a savepoint: on PostgreSQL a unique
        // violation would otherwise abort that whole transaction.
        try {
            $synced = Post::query()->withSavepointIfNeeded(fn (): Post => Post::create([
                'workspace_id' => $source->workspace_id,
                'author_id' => $source->author_id,
                'origin' => PostOrigin::Sync->value,
                'sync_pipeline_id' => $pipeline->id,
                'source_post_id' => $source->id,
                'segments' => $source->segments,
                'base_text' => $source->base_text,
                'mentions' => $source->mentions,
                'status' => PostStatus::Draft->value,
            ]));
        } catch (UniqueConstraintViolationException) {
            return; // Another run already fanned this out.
        }

        // Track copied storage paths outside the transaction: a DB rollback drops the
        // media rows but leaves the physical files behind, so we delete them ourselves.
        /** @var list<array{0: string, 1: string}> $copiedPaths */
        $copiedPaths = [];
        try {
            DB::transaction(function () use ($synced, $source, $destinationIds, &$copiedPaths): void {
                $this->duplicator->copyMediaInto($synced, $this->withMediaFitFor($source, $destinationIds), $copiedPaths);
                // The DraftData carries no placements, so all media rides the head
                // section (SegmentMediaResolver falls back to [0 => allMedia]).
                $this->drafts->syncTargets($synced, array_values($destinationIds), $source->segments ?? [], [], [], $source->mentions ?? [], [], $this->tikTokInboxDrafts($destinationIds));
                $synced->forceFill(['status' => PostStatus::Publishing->value])->save();
            });
        } catch (Throwable $e) {
            foreach ($copiedPaths as [$disk, $path]) {
                Storage::disk($disk)->delete($path);
            }
            $synced->delete(); // Let the backstop retry a clean fan-out.

            throw $e;
        }

        $this->dispatcher->dispatchForPost($synced->fresh(['targets', 'media']));
    }

    /**
     * Send synced posts to TikTok as inbox drafts. A Direct Post needs the
     * creator to pick who can view it by hand (TikTok's Content Sharing
     * Guidelines), which a pipeline can't do, so the creator finishes the post
     * in the TikTok app instead.
     *
     * @param  array<int, string>  $destinationIds
     */
    private function tikTokInboxDrafts(array $destinationIds): DraftData
    {
        $tikTokIds = ConnectedAccount::withoutGlobalScopes()
            ->whereIn('id', $destinationIds)
            ->where('platform', Platform::TikTok->value)
            ->pluck('id')
            ->all();

        return DraftData::fromArray([
            'targets' => array_map(
                static fn (mixed $id): array => [
                    'connected_account_id' => (string) $id,
                    'tiktok' => (new TikTokPostOptions(mode: TikTokPostMode::Inbox))->toArray(),
                ],
                $tikTokIds,
            ),
        ]);
    }

    /**
     * A copy of $source whose media every destination can take in one post, so a
     * native carousel/album does not fail the whole pipeline: mixed media keeps
     * only the images where a destination cannot combine them, and the count is
     * capped at the smallest destination limit.
     *
     * @param  array<int, string>  $destinationIds
     */
    private function withMediaFitFor(Post $source, array $destinationIds): Post
    {
        $platforms = ConnectedAccount::withoutGlobalScopes()
            ->whereIn('id', $destinationIds)
            ->get()
            ->map(static fn (ConnectedAccount $account): Platform => $account->platform);

        $media = $source->media()->get();
        $images = $media->reject(static fn (PostMedia $m): bool => $m->isVideo());
        if ($images->isNotEmpty() && $images->count() < $media->count()
            && $platforms->contains(static fn (Platform $p): bool => ! $p->combinesVideoAndImages())) {
            $media = $images;
        }

        $limit = $platforms->map(static fn (Platform $p): int => $p->maxMedia())->min();

        // Clone so the next pipeline fanning out the same source sees all of its media.
        return (clone $source)->setRelation('media', $media->take($limit)->values());
    }
}
