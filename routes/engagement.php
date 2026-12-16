<?php

declare(strict_types=1);

use App\Http\Controllers\Engagement\EngagementController;
use App\Http\Controllers\Engagement\ReplyImageEditController;
use App\Http\Controllers\Engagement\ReplyMediaController;
use App\Http\Controllers\Engagement\ReplyVideoUploadController;
use App\Http\Controllers\Gifs\ReplyGifController;
use App\Models\PostTarget;
use App\Models\PostTargetReply;
use App\Support\UuidKey;
use Illuminate\Support\Facades\Route;

// Route-model binding runs before WorkspaceMiddleware sets the Context, so scope
// the lookup to the authed user's current workspace (a foreign id 404s).
// UuidKey: Postgres refuses a malformed id, so it must not reach the query.
Route::bind('reply', fn (string $value): PostTargetReply => UuidKey::findOrFail(PostTargetReply::query()
    ->withoutGlobalScopes()
    ->where('workspace_id', request()->user()?->current_workspace_id), $value));

Route::bind('target', fn (string $value): PostTarget => UuidKey::findOrFail(PostTarget::query()
    ->whereHas('post', fn ($q) => $q->where('workspace_id', request()->user()?->current_workspace_id)), $value));

Route::middleware(['auth', 'verified'])->group(function (): void {
    Route::get('engagement', [EngagementController::class, 'index'])
        ->middleware('engagement.enabled')
        ->name('engagement.index');
    Route::get('engagement/{reply}/thread', [EngagementController::class, 'thread'])
        ->middleware('engagement.enabled')->name('engagement.thread');
    Route::post('engagement/read-all', [EngagementController::class, 'markAllRead'])
        ->middleware('engagement.enabled')->name('engagement.read-all');
    Route::post('engagement/{reply}/read', [EngagementController::class, 'markRead'])
        ->middleware('engagement.enabled')->name('engagement.read');
    Route::post('engagement/{reply}/archive', [EngagementController::class, 'archive'])
        ->middleware('engagement.enabled')->name('engagement.archive');
    Route::post('engagement/{reply}/reply', [EngagementController::class, 'respond'])
        ->middleware(['engagement.enabled', 'throttle:30,1'])->name('engagement.respond');
    Route::middleware(['engagement.enabled', 'throttle:60,1'])->group(function (): void {
        Route::post('engagement/{reply}/like', [EngagementController::class, 'like'])->name('engagement.like');
        Route::delete('engagement/{reply}/like', [EngagementController::class, 'unlike'])->name('engagement.unlike');
        Route::delete('engagement/{reply}', [EngagementController::class, 'destroyReply'])->name('engagement.destroy');
    });

    Route::middleware(['engagement.enabled', 'throttle:60,1'])->group(function (): void {
        Route::post('engagement/{reply}/media', [ReplyMediaController::class, 'store'])->name('engagement.media.store');
        Route::patch('engagement/{reply}/media/{media}/alt', [ReplyMediaController::class, 'updateAlt'])->name('engagement.media.alt');
        Route::delete('engagement/{reply}/media/{media}', [ReplyMediaController::class, 'destroy'])->name('engagement.media.destroy');
        Route::post('engagement/{reply}/media/video-url', [ReplyVideoUploadController::class, 'url'])->name('engagement.media.video-url');
        Route::post('engagement/{reply}/media/video', [ReplyVideoUploadController::class, 'store'])->name('engagement.media.video');
        Route::post('engagement/{reply}/image-edit', [ReplyImageEditController::class, 'store'])->name('engagement.image-edit.store');
        Route::put('engagement/{reply}/image-edit/{media}', [ReplyImageEditController::class, 'update'])->name('engagement.image-edit.update');
        Route::post('engagement/{reply}/gifs', [ReplyGifController::class, 'store'])
            ->middleware('gifs.enabled')->name('engagement.gifs.store');
    });
});
