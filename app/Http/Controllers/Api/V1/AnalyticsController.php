<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Analytics\AnalyticsReport;
use App\Services\Analytics\BestPostingTimes;
use App\Support\AnalyticsPostItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;

class AnalyticsController extends Controller
{
    public function summary(Request $request, AnalyticsReport $report): JsonResponse
    {
        $days = $this->days($request, $report);
        $payload = $report->payload($days);

        return response()->json([
            'window' => $report->window($days),
            'summary' => $payload['summary'],
            'comparison' => $payload['comparison'],
        ]);
    }

    public function accounts(Request $request, AnalyticsReport $report): JsonResponse
    {
        $validated = $request->validate(['account_id' => ['nullable', 'string']]);
        $days = $this->days($request, $report);
        $accountId = $validated['account_id'] ?? null;

        $accounts = collect($report->payload($days)['accounts'])
            ->when($accountId, fn ($all, string $id) => $all->where('id', $id))
            ->values()
            ->all();

        return response()->json(['window' => $report->window($days), 'data' => $accounts]);
    }

    public function posts(Request $request, AnalyticsReport $report): JsonResponse
    {
        $validated = $request->validate([
            'account_id' => ['nullable', 'string'],
            'cursor' => ['nullable', 'string'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $page = $report->postPerformance(
            $this->days($request, $report),
            $validated['account_id'] ?? null,
            $validated['cursor'] ?? null,
            (int) ($validated['limit'] ?? 25),
        );

        return response()->json([
            'data' => array_map(AnalyticsPostItem::make(...), $page->items()),
            'next_cursor' => $page->nextCursor()?->encode(),
            'has_more' => $page->hasMorePages(),
        ]);
    }

    public function bestTimes(Request $request, AnalyticsReport $report, BestPostingTimes $times): JsonResponse
    {
        $validated = $request->validate(['account_id' => ['nullable', 'string']]);

        return response()->json($times->compute(
            (string) Context::get('workspace_id'),
            $this->days($request, $report),
            $validated['account_id'] ?? null,
        ));
    }

    private function days(Request $request, AnalyticsReport $report): int
    {
        $validated = $request->validate(['days' => ['nullable', 'integer']]);

        return $report->clampDays(isset($validated['days']) ? (int) $validated['days'] : null);
    }
}
