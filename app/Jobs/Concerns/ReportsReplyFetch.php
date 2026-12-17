<?php

declare(strict_types=1);

namespace App\Jobs\Concerns;

use App\Models\ConnectedAccount;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;

/**
 * Shared reply-fetch bookkeeping for the fetch jobs: parking an account after a
 * rate-limit, and emitting a structured outcome log so otherwise-silent fetch
 * failures (auth expiry, unsupported tier, 429s) are visible at fleet scale.
 */
trait ReportsReplyFetch
{
    /**
     * How far before the last sync point an X poll asks again. Recent search ends
     * 30 seconds before the request and indexes some posts late, and our clock and
     * X's differ, so the newest stored item or the last fetch is not yet a point
     * everything before has arrived by. Items fetched twice match by remote id and
     * raise no event or notification again.
     */
    protected const int SINCE_OVERLAP_SECONDS = 120;

    /**
     * Record how long the platform wants us to wait, so the dispatcher stops
     * queueing this account until then. Returns the delay (seconds) to release by.
     */
    protected function parkForRateLimit(ConnectedAccount $account, ?int $retryAfterSeconds): int
    {
        $seconds = $retryAfterSeconds ?? (int) config('engagement.default_rate_limit_backoff', 900);

        $account->forceFill([
            'engagement_rate_limited_until' => Date::now()->addSeconds($seconds),
        ])->saveQuietly();

        return $seconds;
    }

    /**
     * Sibling of parkForRateLimit() for the messages/DM poller, which has its own
     * `messaging_rate_limited_until` column so a DM rate-limit doesn't also stall
     * engagement polling on the same account (and vice versa).
     */
    protected function parkForMessageRateLimit(ConnectedAccount $account, ?int $retryAfterSeconds): int
    {
        $seconds = $retryAfterSeconds ?? (int) config('messages.default_rate_limit_backoff', 900);

        $account->forceFill([
            'messaging_rate_limited_until' => Date::now()->addSeconds($seconds),
        ])->saveQuietly();

        return $seconds;
    }

    protected function logFetchOutcome(
        string $platform,
        string $accountId,
        string $scope,
        string $outcome,
        int $inserted = 0,
        ?int $retryAfter = null,
    ): void {
        Log::info('engagement.fetch', [
            'platform' => $platform,
            'account_id' => $accountId,
            'scope' => $scope,
            'outcome' => $outcome,
            'inserted' => $inserted,
            'retry_after' => $retryAfter,
        ]);
    }
}
