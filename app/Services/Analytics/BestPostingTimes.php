<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use App\Enums\MetricsStatus;
use App\Enums\PostStatus;
use App\Enums\PostTargetStatus;
use App\Models\PostTarget;
use App\Support\WorkspaceTimezone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;

/**
 * Which weekday/hour slots earn the most engagement, bucketed in the
 * workspace's timezone.
 */
class BestPostingTimes
{
    public const int MIN_POSTS_PER_SLOT = 3;

    public const int MIN_SAMPLE = 10;

    public const int TOP = 5;

    /**
     * @return array{timezone: string, days: int, enough_data: bool, sample_size: int, min_posts_per_slot: int, min_sample: int, top: list<array{weekday: int, hour: int, score: float, posts: int}>, grid: list<array{weekday: int, hour: int, score: float|null, posts: int}>}
     */
    public function compute(string $workspaceId, int $days, ?string $accountId): array
    {
        $timezone = WorkspaceTimezone::for($workspaceId);
        $cutoff = Date::now()->subDays($days);

        // The window is applied in SQL: a target's own posted_at, or the
        // post's published_at when the target has none.
        $targets = PostTarget::query()
            ->select(['id', 'post_id', 'connected_account_id', 'likes', 'comments', 'reposts', 'posted_at'])
            ->with('post:id,published_at')
            ->where('status', PostTargetStatus::Published->value)
            ->where('metrics_status', MetricsStatus::Ok->value)
            ->when($accountId, fn ($query, string $id) => $query->where('connected_account_id', $id))
            ->whereHas('post', fn ($post) => $post
                ->where('workspace_id', $workspaceId)
                ->whereIn('status', [PostStatus::Published->value, PostStatus::Partial->value]))
            ->where(fn (Builder $query) => $query
                ->where('posted_at', '>=', $cutoff)
                ->orWhere(fn (Builder $query) => $query
                    ->whereNull('posted_at')
                    ->whereHas('post', fn ($post) => $post->where('published_at', '>=', $cutoff))))
            ->get()
            ->map(fn (PostTarget $target): array => [
                'account' => $target->connected_account_id,
                'engagement' => $target->likes + $target->comments + $target->reposts,
                'at' => $target->posted_at ?? $target->post->published_at,
            ])
            ->filter(fn (array $row): bool => $row['at'] !== null)
            ->values();

        $accountMeans = $targets->groupBy('account')
            ->map(fn (Collection $rows): float => (float) $rows->avg('engagement'));

        $used = $targets
            ->map(function (array $row) use ($accountId, $accountMeans, $timezone): ?array {
                $value = (float) $row['engagement'];

                if ($accountId === null) {
                    $mean = $accountMeans[$row['account']];
                    if ($mean <= 0.0) {
                        return null;
                    }
                    $value /= $mean;
                }

                $local = $row['at']->setTimezone($timezone);

                return ['weekday' => $local->isoWeekday(), 'hour' => $local->hour, 'value' => $value];
            })
            ->filter()
            ->values();

        $buckets = $used->groupBy(fn (array $row): string => $row['weekday'].'-'.$row['hour']);

        $grid = [];
        for ($weekday = 1; $weekday <= 7; $weekday++) {
            for ($hour = 0; $hour < 24; $hour++) {
                $rows = $buckets->get($weekday.'-'.$hour, collect());
                $posts = $rows->count();
                $grid[] = [
                    'weekday' => $weekday,
                    'hour' => $hour,
                    'score' => $posts >= self::MIN_POSTS_PER_SLOT ? round((float) $rows->avg('value'), 4) : null,
                    'posts' => $posts,
                ];
            }
        }

        $enoughData = $used->count() >= self::MIN_SAMPLE;

        $ranked = [];
        foreach ($grid as $cell) {
            if ($enoughData && $cell['score'] !== null) {
                $ranked[] = [...$cell, 'score' => $cell['score']];
            }
        }
        usort($ranked, fn (array $a, array $b): int => [$b['score'], $b['posts']] <=> [$a['score'], $a['posts']]);
        $top = array_slice($ranked, 0, self::TOP);

        return [
            'timezone' => $timezone,
            'days' => $days,
            'enough_data' => $enoughData,
            'sample_size' => $used->count(),
            'min_posts_per_slot' => self::MIN_POSTS_PER_SLOT,
            'min_sample' => self::MIN_SAMPLE,
            'top' => $top,
            'grid' => $grid,
        ];
    }
}
