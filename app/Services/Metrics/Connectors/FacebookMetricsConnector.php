<?php

declare(strict_types=1);

namespace App\Services\Metrics\Connectors;

use App\Dto\Metrics\AccountMetricsResult;
use App\Dto\Metrics\PostMetricsResult;
use App\Enums\UsageCategory;
use App\Models\ConnectedAccount;
use App\Models\PostTarget;
use App\Services\Metrics\Contracts\MetricsConnector;
use App\Services\Usage\Concerns\TracksUsage;
use App\Support\UsageOperation;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Response;

class FacebookMetricsConnector implements MetricsConnector
{
    use TracksUsage;

    public function __construct(private readonly HttpFactory $http) {}

    private function baseUrl(): string
    {
        return sprintf('https://graph.facebook.com/%s', config('services.facebook.graph_version'));
    }

    public function fetchPost(ConnectedAccount $account, PostTarget $target, array $credentials): PostMetricsResult
    {
        $postId = $target->remote_id;

        if ($postId === null) {
            return PostMetricsResult::failed('Target has no remote id.');
        }

        $token = (string) ($credentials['access_token'] ?? '');

        try {
            $response = $this->fetchCounts($postId, 'likes.summary(true),comments.summary(true),shares', $token);

            // Videos and reels have no `shares` field, and asking for it fails the whole request.
            $isVideo = $response->status() === 400
                && str_contains((string) $response->json('error.message'), 'nonexisting field (shares)');

            if ($isVideo) {
                $response = $this->fetchCounts($postId, 'likes.summary(true),comments.summary(true)', $token);
            }
        } catch (ConnectionException $e) {
            return PostMetricsResult::failed($e->getMessage());
        }

        $this->meter(UsageCategory::ExternalApi, UsageOperation::METRICS_FETCH_POST, $account, $response);

        if ($response->failed()) {
            return match (true) {
                $response->status() === 429 => PostMetricsResult::rateLimited($this->excerpt($response)),
                default => PostMetricsResult::failed($this->excerpt($response)),
            };
        }

        $likes = (int) $response->json('likes.summary.total_count', 0);
        $comments = (int) $response->json('comments.summary.total_count', 0);
        $shares = (int) $response->json('shares.count', 0);

        if ($isVideo) {
            $insights = $this->fetchInsights($account, $postId.'/video_insights', [], $token);
            // Video shares only come from insights, so keep the last count when that call gives nothing.
            $shares = $insights === [] ? (int) $target->shares : (int) ($insights['post_video_social_actions']['SHARE'] ?? 0);
            $impressions = $insights['fb_reels_total_plays'] ?? $insights['total_video_views'] ?? null;
        } else {
            $insights = $this->fetchInsights($account, $postId.'/insights', ['metric' => 'post_impressions'], $token);
            $impressions = $insights['post_impressions'] ?? null;
        }

        $impressions = is_numeric($impressions) ? (int) $impressions : null;

        return PostMetricsResult::ok($likes, $comments, 0, $impressions, $response->json(), shares: $shares);
    }

    private function fetchCounts(string $postId, string $fields, string $token): Response
    {
        return $this->http
            ->timeout(10)
            ->connectTimeout(5)
            ->acceptJson()
            ->get($this->baseUrl().'/'.$postId, ['fields' => $fields, 'access_token' => $token]);
    }

    /**
     * @param  array<string, string>  $query
     * @return array<string, mixed>
     */
    private function fetchInsights(ConnectedAccount $account, string $path, array $query, string $token): array
    {
        try {
            $response = $this->http
                ->timeout(10)
                ->connectTimeout(5)
                ->acceptJson()
                ->get($this->baseUrl().'/'.$path, [...$query, 'access_token' => $token]);
        } catch (ConnectionException) {
            return [];
        }

        $this->meter(UsageCategory::ExternalApi, UsageOperation::METRICS_FETCH_POST, $account, $response);

        if ($response->failed()) {
            return [];
        }

        return collect((array) $response->json('data', []))
            ->mapWithKeys(fn (array $metric): array => [(string) ($metric['name'] ?? '') => $metric['values'][0]['value'] ?? null])
            ->all();
    }

    public function fetchAccount(ConnectedAccount $account, array $credentials): AccountMetricsResult
    {
        try {
            $response = $this->http
                ->timeout(10)
                ->connectTimeout(5)
                ->acceptJson()
                ->get($this->baseUrl().'/'.$account->remote_account_id, [
                    'fields' => 'followers_count,fan_count',
                    'access_token' => (string) ($credentials['access_token'] ?? ''),
                ]);
        } catch (ConnectionException $e) {
            return AccountMetricsResult::failed($e->getMessage());
        }

        $this->meter(UsageCategory::ExternalApi, UsageOperation::METRICS_FETCH_ACCOUNT, $account, $response);

        if ($response->failed()) {
            return match (true) {
                $response->status() === 429 => AccountMetricsResult::rateLimited($this->excerpt($response)),
                default => AccountMetricsResult::failed($this->excerpt($response)),
            };
        }

        $followers = $response->json('followers_count') ?? $response->json('fan_count', 0);

        return AccountMetricsResult::ok((int) $followers, raw: $response->json());
    }

    private function excerpt(Response $response): string
    {
        return (string) ($response->json('error.message') ?? mb_substr($response->body(), 0, 200));
    }
}
