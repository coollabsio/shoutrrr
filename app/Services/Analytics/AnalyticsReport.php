<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use App\Enums\MetricsStatus;
use App\Enums\Platform;
use App\Enums\PostStatus;
use App\Models\AccountMetric;
use App\Models\ConnectedAccount;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\PostTargetMetric;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;

/**
 * The analytics computation behind the analytics page, the REST API and MCP.
 * Every query relies on the Context `workspace_id` global scopes.
 */
class AnalyticsReport
{
    public const int MIN_DAYS = 7;

    public const int MAX_DAYS = 365;

    public const int DEFAULT_DAYS = 90;

    public function clampDays(?int $days): int
    {
        return max(self::MIN_DAYS, min(self::MAX_DAYS, $days ?? self::DEFAULT_DAYS));
    }

    /**
     * @return array{from: string, to: string, days: int, timezone: string}
     */
    public function window(int $days): array
    {
        return [
            'from' => Date::now()->subDays($days)->toIso8601String(),
            'to' => Date::now()->toIso8601String(),
            'days' => $days,
            'timezone' => (string) config('app.timezone'),
        ];
    }

    /**
     * Published posts in the window with their per-target numbers, newest
     * first. `published_at` stays a Carbon instance so the keyset cursor is
     * built from the stored value; serialise it at the edge.
     *
     * @return CursorPaginator<int, array{id: string, title: string, published_at: CarbonImmutable|null, engagement: int, targets: array<int, array{id: string, connected_account_id: string, platform: string, likes: int, comments: int, reposts: int, impressions: int|null, metrics_status: string|null, captured_at: string|null}>}>
     */
    public function postPerformance(int $days, ?string $accountId, ?string $cursor, int $limit): CursorPaginator
    {
        return Post::query()
            ->with('targets')
            ->whereIn('status', [PostStatus::Published->value, PostStatus::Partial->value])
            ->whereNotNull('published_at')
            ->where('published_at', '>=', Date::now()->subDays($days))
            ->when($accountId, fn ($query, string $id) => $query->whereHas(
                'targets',
                fn ($targets) => $targets->where('connected_account_id', $id),
            ))
            ->orderBy('published_at', 'desc')
            ->orderBy('id', 'desc')
            ->cursorPaginate($limit, ['*'], 'cursor', $cursor)
            ->through(function (Post $post) use ($accountId): array {
                $targets = $post->targets
                    ->when($accountId, fn (Collection $all) => $all->where('connected_account_id', $accountId))
                    ->values();

                return [
                    'id' => $post->id,
                    'title' => $this->resolveTitle($post),
                    'published_at' => $post->published_at,
                    'engagement' => (int) $targets->sum(fn (PostTarget $t): int => $t->likes + $t->comments + $t->reposts),
                    'targets' => $targets
                        ->map(fn (PostTarget $t): array => $this->targetNumbers($t))
                        ->all(),
                ];
            });
    }

    /**
     * Per-target numbers for one post with each target's capture history,
     * oldest first.
     *
     * @return array<int, array<string, mixed>>
     */
    public function postMetrics(Post $post): array
    {
        return $post->targets()
            ->with('metrics')
            ->get()
            ->map(fn (PostTarget $t): array => [
                ...$this->targetNumbers($t),
                'history' => $t->metrics
                    ->map(fn (PostTargetMetric $m): array => [
                        'captured_at' => $m->captured_at->toIso8601String(),
                        'likes' => $m->likes,
                        'comments' => $m->comments,
                        'reposts' => $m->reposts,
                        'impressions' => $m->impressions,
                    ])
                    ->values()
                    ->all(),
            ])
            ->values()
            ->all();
    }

    /**
     * @return array{id: string, connected_account_id: string, platform: string, likes: int, comments: int, reposts: int, impressions: int|null, metrics_status: string|null, captured_at: string|null}
     */
    private function targetNumbers(PostTarget $target): array
    {
        return [
            'id' => $target->id,
            'connected_account_id' => $target->connected_account_id,
            'platform' => $target->platform->value,
            'likes' => $target->likes,
            'comments' => $target->comments,
            'reposts' => $target->reposts,
            'impressions' => $target->impressions,
            'metrics_status' => $target->metrics_status?->value,
            'captured_at' => $target->metrics_captured_at?->toIso8601String(),
        ];
    }

    /**
     * @return array{accounts: array<int, array<string, mixed>>, posts: array<int, array<string, mixed>>, summary: array<string, mixed>, comparison: array{top: array<int, array<string, mixed>>, bottom: array<int, array<string, mixed>>}}
     */
    public function payload(int $days): array
    {
        $from = Date::now()->subDays($days);
        $previousFrom = Date::now()->subDays($days * 2);

        // Platforms without account metrics (Discord webhooks, TikTok) have no
        // follower counts — omit them from the follower growth chart and account
        // cards entirely.
        $accounts = ConnectedAccount::query()
            ->whereIn('platform', collect(Platform::cases())
                ->filter(fn (Platform $platform): bool => $platform->supportsAccountMetrics())
                ->map(fn (Platform $platform): string => $platform->value)
                ->values()
                ->all())
            ->with(['metrics' => fn ($q) => $q
                ->where('captured_at', '>=', $from)
                ->orderBy('captured_at')
                // Drop the per-row `raw` API-response JSON blob — the series only
                // needs follower/following counts.
                ->select(['id', 'connected_account_id', 'captured_at', 'followers', 'following'])])
            ->get()
            ->map(fn (ConnectedAccount $account): array => [
                'id' => $account->id,
                'platform' => $account->platform->value,
                'handle' => $account->handle,
                'display_name' => $account->display_name,
                'avatar_url' => $account->avatar_url,
                'status' => $account->metrics_status?->value,
                'latest_followers' => $account->metrics->last()?->followers,
                'followers_delta' => $this->followerDelta($account->metrics),
                'series' => $this->downsampleDaily($account->metrics),
            ])->all();

        $posts = Post::query()
            ->with('targets:id,post_id,platform,likes,comments,reposts,metrics_status')
            ->whereIn('status', [PostStatus::Published->value, PostStatus::Partial->value])
            ->whereNotNull('published_at')
            ->where('published_at', '>=', $from)
            ->orderBy('published_at')
            ->get();

        $markers = $posts->map(fn (Post $post): array => [
            'id' => $post->id,
            'title' => $this->resolveTitle($post),
            'published_at' => $post->published_at?->toIso8601String(),
            'platforms' => $post->targets->pluck('platform')->map(fn ($p): string => $p->value)->unique()->values()->all(),
        ])->all();

        $ranked = $posts
            ->filter(fn (Post $post): bool => $post->targets->contains(
                fn (PostTarget $t): bool => $t->metrics_status === MetricsStatus::Ok,
            ))
            ->map(fn (Post $post): array => [
                'id' => $post->id,
                'title' => $this->resolveTitle($post),
                'published_at' => $post->published_at?->toIso8601String(),
                'platforms' => $post->targets->pluck('platform')->map(fn ($p): string => $p->value)->unique()->values()->all(),
                'engagement' => (int) $post->targets->sum(fn (PostTarget $t): int => $t->likes + $t->comments + $t->reposts),
            ])
            ->sortByDesc('engagement')
            ->values();

        $comparisonTop = $ranked->count() < 10
            ? $ranked->values()->all()
            : $ranked->take(5)->values()->all();

        $comparisonBottom = $ranked->count() < 10
            ? []
            : $ranked->reverse()->take(5)->values()->all();

        return [
            'accounts' => $accounts,
            'posts' => $markers,
            'summary' => $this->buildSummary(
                $accounts,
                (int) $ranked->sum('engagement'),
                $posts->count(),
                $previousFrom,
                $from,
            ),
            'comparison' => [
                'top' => $comparisonTop,
                'bottom' => $comparisonBottom,
            ],
        ];
    }

    /**
     * The headline numbers — total followers, engagement, and posts published.
     * The follower delta is growth across the selected window; the engagement
     * and posts deltas compare against the previous equal-length window. Deltas
     * are null when there's no honest baseline to compare against.
     *
     * @param  array<int, array<string, mixed>>  $accounts
     * @return array{
     *     account_count: int,
     *     followers: array{value: int, delta: int|null},
     *     engagement: array{value: int, delta: int|null},
     *     posts: array{value: int, delta: int|null},
     * }
     */
    private function buildSummary(array $accounts, int $totalEngagement, int $postsCount, CarbonInterface $previousFrom, CarbonInterface $from): array
    {
        $accountsCollection = collect($accounts);

        $totalFollowers = (int) $accountsCollection->sum(fn (array $a): int => (int) ($a['latest_followers'] ?? 0));
        $trackedDeltas = $accountsCollection->pluck('followers_delta')->filter(fn ($d): bool => $d !== null);
        $followersDelta = $trackedDeltas->isEmpty() ? null : (int) $trackedDeltas->sum();

        // Previous window — only used as a baseline for the delta chips.
        $previousPosts = Post::query()
            ->with('targets:id,post_id,platform,likes,comments,reposts,metrics_status')
            ->whereIn('status', [PostStatus::Published->value, PostStatus::Partial->value])
            ->whereNotNull('published_at')
            ->where('published_at', '>=', $previousFrom)
            ->where('published_at', '<', $from)
            ->get();

        // Engagement is only measurable on posts that captured Ok metrics, so the
        // baseline for the engagement delta must also require such a post — a
        // previous window of unmeasured posts is not a zero baseline.
        $previousMeasuredPosts = $previousPosts->filter(fn (Post $post): bool => $post->targets->contains(
            fn (PostTarget $t): bool => $t->metrics_status === MetricsStatus::Ok,
        ));
        $hasEngagementBaseline = $previousMeasuredPosts->isNotEmpty();
        $previousEngagement = (int) $previousMeasuredPosts->sum(
            fn (Post $post): int => (int) $post->targets->sum(fn (PostTarget $t): int => $t->likes + $t->comments + $t->reposts),
        );

        $hasPostBaseline = $previousPosts->isNotEmpty();

        return [
            'account_count' => $accountsCollection->count(),
            'followers' => [
                'value' => $totalFollowers,
                'delta' => $followersDelta,
            ],
            'engagement' => [
                'value' => $totalEngagement,
                'delta' => $hasEngagementBaseline ? $totalEngagement - $previousEngagement : null,
            ],
            'posts' => [
                'value' => $postsCount,
                'delta' => $hasPostBaseline ? $postsCount - $previousPosts->count() : null,
            ],
        ];
    }

    /**
     * Change in followers across the window: latest reading minus the earliest.
     * Null unless there are at least two comparable readings.
     *
     * @param  Collection<int, AccountMetric>  $metrics
     */
    private function followerDelta(Collection $metrics): ?int
    {
        if ($metrics->count() < 2) {
            return null;
        }

        $first = $metrics->first()?->followers;
        $last = $metrics->last()?->followers;

        if ($first === null || $last === null) {
            return null;
        }

        return $last - $first;
    }

    /**
     * Collapse a chronologically-ordered metric collection to one point per day
     * (the last reading of each day), bounding the series sent to the client
     * regardless of how often metrics are captured.
     *
     * @param  Collection<int, AccountMetric>  $metrics
     * @return array<int, array{at: string, followers: int|null, following: int|null}>
     */
    private function downsampleDaily(Collection $metrics): array
    {
        return $metrics
            ->groupBy(fn (AccountMetric $m): string => $m->captured_at->toDateString())
            ->map(fn (Collection $dayMetrics): AccountMetric => $dayMetrics->last())
            ->map(fn (AccountMetric $m): array => [
                'at' => $m->captured_at->toIso8601String(),
                'followers' => $m->followers,
                'following' => $m->following,
            ])
            ->values()
            ->all();
    }

    private function resolveTitle(Post $post): string
    {
        $first = trim((string) Str::of($post->base_text)->explode("\n")->first());

        return Str::limit($first, 60) ?: 'Untitled post';
    }
}
