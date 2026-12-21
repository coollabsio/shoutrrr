<?php

use App\Console\Commands\CaptureMetrics;
use App\Console\Commands\DispatchDueMessageFetches;
use App\Console\Commands\DispatchDuePosts;
use App\Console\Commands\DispatchDueReplyFetches;
use App\Console\Commands\DispatchDueReposts;
use App\Console\Commands\PollNativePosts;
use App\Console\Commands\PruneAbandonedUploads;
use App\Console\Commands\PruneIdempotencyKeys;
use App\Console\Commands\PruneMcpBindings;
use App\Console\Commands\PruneUsageEvents;
use App\Console\Commands\PruneWebhookDeliveries;
use App\Console\Commands\ReconcileSyncFanOut;
use App\Console\Commands\ReconcileUsageCounters;
use App\Console\Commands\RefreshAccountAvatars;
use App\Console\Commands\RefreshCommunityStats;
use App\Console\Commands\RefreshExpiringTokens;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command(DispatchDuePosts::class)->everyMinute()->withoutOverlapping();
Schedule::command(RefreshExpiringTokens::class)->everyFifteenMinutes()->withoutOverlapping();
Schedule::command(RefreshAccountAvatars::class)->everySixHours()->withoutOverlapping();
Schedule::command(PruneMcpBindings::class)->hourly();
Schedule::command(PruneIdempotencyKeys::class)->hourly();
Schedule::command(PruneAbandonedUploads::class)->hourly();

if (config('metrics.enabled')) {
    Schedule::command(CaptureMetrics::class)->everyFifteenMinutes()->withoutOverlapping();
}

if (config('engagement.enabled')) {
    Schedule::command(DispatchDueReplyFetches::class)->everyFifteenMinutes()->withoutOverlapping();
}

if (config('messages.enabled')) {
    Schedule::command(DispatchDueMessageFetches::class)->everyFifteenMinutes()->withoutOverlapping();
}

if (config('repost.enabled')) {
    Schedule::command(DispatchDueReposts::class)->everyFifteenMinutes()->withoutOverlapping();
}

if (config('sync.enabled')) {
    Schedule::command(ReconcileSyncFanOut::class)->everyFiveMinutes()->withoutOverlapping();
    Schedule::command(PollNativePosts::class)->everyFifteenMinutes()->withoutOverlapping();
}

Schedule::command(ReconcileUsageCounters::class)->dailyAt('02:10')->withoutOverlapping();
Schedule::command(PruneUsageEvents::class)->dailyAt('02:20');
Schedule::command(PruneWebhookDeliveries::class)->dailyAt('02:30');

if (! config('subscriptions.enabled')) {
    Schedule::command(RefreshCommunityStats::class)->daily()->withoutOverlapping();
}
