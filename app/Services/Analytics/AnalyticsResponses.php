<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use App\Support\AnalyticsPostItem;
use App\Support\ApiCursor;
use Illuminate\Validation\ValidationException;

/**
 * The response shapes and input rules for analytics over REST and MCP, kept in
 * one place so the controller and the tools cannot drift.
 */
class AnalyticsResponses
{
    public const int DEFAULT_LIMIT = 25;

    public function __construct(private readonly AnalyticsReport $report, private readonly BestPostingTimes $bestTimes) {}

    /**
     * @return array<string, list<string>>
     */
    public static function rules(bool $account = false, bool $paginated = false): array
    {
        return [
            'days' => ['nullable', 'integer'],
            ...($account ? ['account_id' => ['nullable', 'string']] : []),
            ...($paginated ? [
                'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
                'cursor' => ['nullable', 'string'],
            ] : []),
        ];
    }

    /**
     * @param  array<string, mixed>  $input  validated input
     * @return array<string, mixed>
     */
    public function summary(array $input): array
    {
        $days = $this->days($input);
        $payload = $this->report->payload($days);

        return [
            'window' => $this->report->window($days),
            'summary' => $payload['summary'],
            'comparison' => $payload['comparison'],
        ];
    }

    /**
     * @param  array<string, mixed>  $input  validated input
     * @return array<string, mixed>
     */
    public function accounts(array $input): array
    {
        $days = $this->days($input);
        $accountId = $input['account_id'] ?? null;

        return [
            'window' => $this->report->window($days),
            'data' => collect($this->report->payload($days)['accounts'])
                ->when($accountId, fn ($all, string $id) => $all->where('id', $id))
                ->values()
                ->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $input  validated input
     * @return array<string, mixed>
     *
     * @throws ValidationException on a cursor this list did not issue
     */
    public function posts(array $input): array
    {
        $days = $this->days($input);
        $page = $this->report->postPerformance(
            $days,
            $input['account_id'] ?? null,
            ApiCursor::check(is_string($input['cursor'] ?? null) ? $input['cursor'] : null, ['published_at' => ApiCursor::TIMESTAMP, 'id' => ApiCursor::UUID]),
            (int) ($input['limit'] ?? self::DEFAULT_LIMIT),
        );

        return [
            'window' => $this->report->window($days),
            'data' => array_map(AnalyticsPostItem::make(...), $page->items()),
            'next_cursor' => $page->nextCursor()?->encode(),
            'has_more' => $page->hasMorePages(),
        ];
    }

    /**
     * @param  array<string, mixed>  $input  validated input
     * @return array<string, mixed>
     */
    public function bestTimes(string $workspaceId, array $input): array
    {
        return $this->bestTimes->compute($workspaceId, $this->days($input), $input['account_id'] ?? null);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function days(array $input): int
    {
        return $this->report->clampDays(isset($input['days']) ? (int) $input['days'] : null);
    }
}
