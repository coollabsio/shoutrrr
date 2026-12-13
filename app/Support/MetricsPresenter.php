<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\MetricsStatus;
use App\Enums\PostTargetStatus;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\PostTargetMetric;

final class MetricsPresenter
{
    /**
     * @return array{supported: bool, captured_at: string|null, totals: array{likes: int, comments: int, reposts: int, shares: int, saves: int}, targets: list<array{id: string, platform: string, handle: string|null, display_name: string|null, avatar_url: string|null, status: string|null, likes: int, comments: int, reposts: int, shares: int, saves: int, impressions: int|null, captured_at: string|null, series: array<int, array{at: string, likes: int, comments: int, reposts: int, shares: int, saves: int, impressions: int|null}>}>}
     */
    public static function forPost(Post $post): array
    {
        $post->loadMissing(['targets.account', 'targets.metrics']);

        $targets = $post->targets
            ->filter(fn (PostTarget $t): bool => $t->status === PostTargetStatus::Published)
            ->values();

        $totals = array_fill_keys(PostTarget::COUNTS, 0);
        $capturedAt = null;
        $supported = false;
        $rows = [];

        foreach ($targets as $target) {
            $isOk = $target->metrics_status === MetricsStatus::Ok;
            $supported = $supported || $target->metrics_status !== MetricsStatus::Unsupported;

            if ($isOk) {
                foreach (PostTarget::COUNTS as $count) {
                    $totals[$count] += (int) $target->{$count};
                }

                $at = $target->metrics_captured_at?->toIso8601String();
                if ($at !== null && ($capturedAt === null || $at > $capturedAt)) {
                    $capturedAt = $at;
                }
            }

            $rows[] = [
                'id' => $target->id,
                'platform' => $target->platform->value,
                'handle' => $target->account?->handle,
                'display_name' => $target->account?->display_name,
                'avatar_url' => $target->account?->avatar_url,
                'status' => $target->metrics_status?->value,
                ...self::counts($target),
                'impressions' => $target->impressions,
                'captured_at' => $target->metrics_captured_at?->toIso8601String(),
                'series' => $target->metrics
                    ->sortBy('captured_at')
                    ->map(fn (PostTargetMetric $m): array => [
                        'at' => $m->captured_at->toIso8601String(),
                        ...self::counts($m),
                        'impressions' => $m->impressions,
                    ])->values()->all(),
            ];
        }

        return [
            'supported' => $supported,
            'captured_at' => $capturedAt,
            'totals' => $totals,
            'targets' => $rows,
        ];
    }

    /** @return array{likes: int, comments: int, reposts: int, shares: int, saves: int} */
    private static function counts(PostTarget|PostTargetMetric $row): array
    {
        return [
            'likes' => (int) $row->likes,
            'comments' => (int) $row->comments,
            'reposts' => (int) $row->reposts,
            'shares' => (int) $row->shares,
            'saves' => (int) $row->saves,
        ];
    }
}
