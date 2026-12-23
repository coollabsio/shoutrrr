<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\Platform;
use App\Models\Post;
use App\Services\Analytics\AnalyticsReport;
use App\Services\Analytics\BestPostingTimes;
use App\Support\InstanceSettings;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class AnalyticsController extends Controller
{
    public function index(Request $request, InstanceSettings $settings, AnalyticsReport $report, BestPostingTimes $bestTimes): Response
    {
        abort_unless($request->user()->can('viewAny', Post::class), 403);

        $days = $report->clampDays($request->integer('days', 90));

        return Inertia::render('analytics/index', [
            ...$report->payload($days),
            'bestTimes' => fn (): array => $bestTimes->compute((string) $request->user()->current_workspace_id, $days, null),
            'rangeDays' => $days,
            'polling' => [
                'post_metrics_enabled' => collect(Platform::cases())
                    ->mapWithKeys(fn (Platform $platform): array => [
                        $platform->value => $settings->postMetricsPollingEnabled($platform),
                    ])
                    ->all(),
                'account_metrics_enabled' => collect(Platform::cases())
                    ->mapWithKeys(fn (Platform $platform): array => [
                        $platform->value => $settings->accountMetricsPollingEnabled($platform),
                    ])
                    ->all(),
            ],
        ]);
    }
}
