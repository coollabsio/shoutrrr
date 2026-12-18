<?php

declare(strict_types=1);

use App\Enums\PostStatus;
use App\Http\Controllers\AccountSets\AccountSetController;
use App\Http\Controllers\AnalyticsController;
use App\Http\Controllers\Gifs\PostGifController;
use App\Http\Controllers\Posts\CalendarController;
use App\Http\Controllers\Posts\ComposerController;
use App\Http\Controllers\Posts\NextSlotController;
use App\Http\Controllers\Posts\PostController;
use App\Http\Controllers\Posts\PostImageEditController;
use App\Http\Controllers\Posts\PostingScheduleController;
use App\Http\Controllers\Posts\PostMediaContentController;
use App\Http\Controllers\Posts\PostMediaController;
use App\Http\Controllers\Posts\PostMetricsRefreshController;
use App\Http\Controllers\Posts\PostQueueController;
use App\Http\Controllers\Posts\PostScheduleController;
use App\Http\Controllers\Posts\PostShareController;
use App\Http\Controllers\Posts\PostTargetRetryController;
use App\Http\Controllers\Posts\PostVideoUploadController;
use App\Http\Controllers\Posts\PublishController;
use App\Models\AccountSet;
use App\Models\Post;
use App\Models\PostShare;
use App\Models\PostTarget;
use App\Support\UuidKey;
use Illuminate\Support\Facades\Route;

// Route-model binding runs before WorkspaceMiddleware sets the Context, so scope
// each lookup to the authed user's current workspace (a foreign id 404s).
// UuidKey: Postgres refuses a malformed id, so it must not reach the query.
Route::bind('post', fn (string $value): Post => UuidKey::findOrFail(Post::query()
    ->where('workspace_id', request()->user()?->current_workspace_id)
    ->where('status', '!=', PostStatus::Deleted->value), $value));

Route::bind('account_set', fn (string $value): AccountSet => UuidKey::findOrFail(AccountSet::query()
    ->where('workspace_id', request()->user()?->current_workspace_id), $value));

Route::bind('target', fn (string $value): PostTarget => UuidKey::findOrFail(PostTarget::query()
    ->whereHas('post', fn ($query) => $query
        ->where('workspace_id', request()->user()?->current_workspace_id)
        ->whereKey(request()->route('post') instanceof Post ? request()->route('post')->id : request()->route('post'))), $value));

Route::bind('share', fn (string $value): PostShare => UuidKey::findOrFail(PostShare::query(), $value));

Route::middleware(['auth', 'verified'])->group(function (): void {
    Route::get('analytics', [AnalyticsController::class, 'index'])->middleware('metrics.enabled')->name('analytics.index');

    Route::get('calendar', [CalendarController::class, 'redirectToCurrent'])->name('calendar.index');
    Route::get('calendar/{yyyymm}', [CalendarController::class, 'show'])
        ->where('yyyymm', '\d{4}-\d{2}')->name('calendar.month');

    Route::get('queue', [PostingScheduleController::class, 'show'])->name('queue.show');
    Route::put('queue', [PostingScheduleController::class, 'update'])->name('queue.update');

    Route::get('posts/next-slot', [NextSlotController::class, 'show'])->name('posts.next-slot');
    Route::get('posts', [PostController::class, 'index'])->name('posts.index');

    Route::post('posts', [PostController::class, 'store'])->name('posts.store');
    Route::put('posts/{post}', [PostController::class, 'update'])->name('posts.update');
    Route::get('posts/{post}', [ComposerController::class, 'show'])->name('posts.show');
    Route::delete('posts/{post}', [PostController::class, 'destroy'])->name('posts.destroy');
    // Throttled: each call copies every media file on the source post.
    Route::post('posts/{post}/duplicate', [PostController::class, 'duplicate'])
        ->middleware('throttle:30,1')->name('posts.duplicate');
    Route::put('posts/{post}/schedule', [PostScheduleController::class, 'update'])->name('posts.schedule');
    Route::post('posts/{post}/queue', [PostQueueController::class, 'store'])->name('posts.queue');
    Route::post('posts/{post}/publish', [PublishController::class, 'store'])->name('posts.publish');
    Route::post('posts/{post}/targets/{target}/retry', [PostTargetRetryController::class, 'store'])->name('posts.targets.retry');
    // Bypasses the queued job's own per-platform rate limiting (dispatchSync runs
    // inline, skipping queue middleware), so throttle here — each hit is a real,
    // metered X API read across every published target on the post.
    Route::post('posts/{post}/metrics/refresh', [PostMetricsRefreshController::class, 'store'])
        ->middleware(['metrics.enabled', 'throttle:10,1'])->name('posts.metrics.refresh');
    // Media uploads are throttled to bound abuse (presigned-URL minting / storage flooding).
    Route::middleware('throttle:60,1')->group(function (): void {
        Route::post('posts/{post}/media', [PostMediaController::class, 'store'])->name('posts.media.store');
        Route::patch('posts/{post}/media/{media}/alt', [PostMediaController::class, 'updateAlt'])->name('posts.media.alt');
        Route::post('posts/{post}/media/video-url', [PostVideoUploadController::class, 'url'])->name('posts.media.video-url');
        Route::post('posts/{post}/media/video', [PostVideoUploadController::class, 'store'])->name('posts.media.video');
        Route::post('posts/{post}/image-edit', [PostImageEditController::class, 'store'])->name('posts.image-edit.store');
        Route::put('posts/{post}/image-edit/{media}', [PostImageEditController::class, 'update'])->name('posts.image-edit.update');
        Route::post('posts/{post}/gifs', [PostGifController::class, 'store'])
            ->middleware('gifs.enabled')->name('posts.gifs.store');
    });
    Route::delete('posts/{post}/media/{media}', [PostMediaController::class, 'destroy'])->name('posts.media.destroy');

    // Same-origin proxy for editor fetches — the storage bucket serves display
    // URLs without CORS headers, which blocks the canvas-based image/video editors.
    Route::get('media/{media}/raw', [PostMediaContentController::class, 'show'])->name('media.raw');

    Route::get('posts/{post}/shares', [PostShareController::class, 'index'])->name('posts.shares.index');
    Route::post('posts/{post}/shares', [PostShareController::class, 'store'])->name('posts.shares.store');
    Route::delete('posts/{post}/shares/{share}', [PostShareController::class, 'destroy'])->name('posts.shares.destroy');

    Route::post('account-sets', [AccountSetController::class, 'store'])->name('account-sets.store');
    Route::put('account-sets/{account_set}', [AccountSetController::class, 'update'])->name('account-sets.update');
    Route::delete('account-sets/{account_set}', [AccountSetController::class, 'destroy'])->name('account-sets.destroy');
});
