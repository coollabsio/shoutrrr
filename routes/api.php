<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\AccountSetsController;
use App\Http\Controllers\Api\V1\AnalyticsController;
use App\Http\Controllers\Api\V1\CalendarController;
use App\Http\Controllers\Api\V1\CommentsController;
use App\Http\Controllers\Api\V1\CommentThreadsController;
use App\Http\Controllers\Api\V1\ConnectedAccountsController;
use App\Http\Controllers\Api\V1\ConversationsController;
use App\Http\Controllers\Api\V1\MediaController;
use App\Http\Controllers\Api\V1\PostActionsController;
use App\Http\Controllers\Api\V1\PostingScheduleController;
use App\Http\Controllers\Api\V1\PostsController;
use App\Http\Controllers\Api\V1\SharesController;
use App\Http\Controllers\Api\V1\WebhookDeliveriesController;
use App\Http\Controllers\Api\V1\WebhooksController;
use App\Http\Middleware\IdempotentRequests;
use App\Http\Middleware\RecordApiUsage;
use App\Http\Middleware\RequireWriteScope;
use App\Http\Middleware\ResolveApiWorkspace;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:api', ResolveApiWorkspace::class, 'throttle:api', RecordApiUsage::class])
    ->group(function (): void {
        Route::get('connected-accounts', [ConnectedAccountsController::class, 'index']);
        Route::get('posts', [PostsController::class, 'index']);
        Route::get('posts/{id}', [PostsController::class, 'show']);
        Route::get('posts/{id}/check', [PostsController::class, 'check']);
        Route::get('account-sets', [AccountSetsController::class, 'index']);
        Route::get('calendar', [CalendarController::class, 'index']);
        Route::get('posting-schedule', [PostingScheduleController::class, 'show']);
        Route::get('posts/{id}/shares', [SharesController::class, 'index']);
        Route::get('webhooks', [WebhooksController::class, 'index']);
        Route::get('webhooks/{id}', [WebhooksController::class, 'show']);
        Route::get('webhooks/{id}/deliveries', [WebhookDeliveriesController::class, 'index']);
        Route::get('webhooks/{id}/deliveries/{deliveryId}', [WebhookDeliveriesController::class, 'show']);

        Route::middleware('metrics.enabled')->group(function (): void {
            Route::get('analytics/summary', [AnalyticsController::class, 'summary']);
            Route::get('analytics/accounts', [AnalyticsController::class, 'accounts']);
            Route::get('analytics/posts', [AnalyticsController::class, 'posts']);
            Route::get('analytics/best-times', [AnalyticsController::class, 'bestTimes']);
            Route::get('posts/{id}/metrics', [PostsController::class, 'metrics']);
        });

        Route::middleware('engagement.enabled')->group(function (): void {
            Route::get('comment-threads', [CommentThreadsController::class, 'index']);
            Route::get('comment-threads/{id}', [CommentThreadsController::class, 'show']);

            Route::middleware([RequireWriteScope::class, IdempotentRequests::class])->group(function (): void {
                Route::post('comment-threads/read-all', [CommentThreadsController::class, 'readAll']);
                Route::post('comment-threads/{id}/read', [CommentThreadsController::class, 'read']);
                Route::post('comment-threads/{id}/archive', [CommentThreadsController::class, 'archive']);

                Route::post('comments/{id}/replies', [CommentsController::class, 'reply']);
                Route::post('comments/{id}/like', [CommentsController::class, 'like']);
                Route::delete('comments/{id}/like', [CommentsController::class, 'unlike']);
                Route::delete('comments/{id}', [CommentsController::class, 'destroy']);
            });
        });

        Route::middleware('messages.enabled')->group(function (): void {
            Route::get('conversations', [ConversationsController::class, 'index']);
            Route::get('conversations/{id}/messages', [ConversationsController::class, 'messages']);

            Route::middleware([RequireWriteScope::class, IdempotentRequests::class])->group(function (): void {
                Route::post('conversations/{id}/messages', [ConversationsController::class, 'send']);
                Route::post('conversations/{id}/read', [ConversationsController::class, 'read']);
                Route::post('conversations/{id}/archive', [ConversationsController::class, 'archive']);
            });
        });

        // Not idempotent-stored: the response carries the share link's secret,
        // which ShareService only ever keeps hashed.
        Route::post('posts/{id}/shares', [SharesController::class, 'store'])->middleware(RequireWriteScope::class);

        // Not idempotent-stored either: these responses carry the signing secret.
        Route::post('webhooks', [WebhooksController::class, 'store'])->middleware(RequireWriteScope::class);
        Route::post('webhooks/{id}/rotate-secret', [WebhooksController::class, 'rotateSecret'])->middleware(RequireWriteScope::class);

        Route::middleware([RequireWriteScope::class, IdempotentRequests::class])->group(function (): void {
            Route::post('posts', [PostsController::class, 'store']);
            Route::patch('posts/{id}', [PostsController::class, 'update']);
            Route::delete('posts/{id}', [PostsController::class, 'destroy']);

            Route::post('posts/{id}/schedule', [PostActionsController::class, 'schedule']);
            Route::post('posts/{id}/queue', [PostActionsController::class, 'queue']);
            Route::post('posts/{id}/publish', [PostActionsController::class, 'publish']);
            Route::post('posts/{id}/targets/{targetId}/retry', [PostActionsController::class, 'retry']);

            Route::delete('posts/{id}/shares/{shareId}', [SharesController::class, 'destroy']);

            Route::post('media', [MediaController::class, 'store']);
            Route::post('media/video/upload-url', [MediaController::class, 'videoUploadUrl']);
            Route::post('media/video', [MediaController::class, 'storeVideo']);
            Route::delete('media/{mediaId}', [MediaController::class, 'destroy']);

            Route::post('account-sets', [AccountSetsController::class, 'store']);
            Route::patch('account-sets/{set}', [AccountSetsController::class, 'update']);
            Route::delete('account-sets/{set}', [AccountSetsController::class, 'destroy']);

            Route::patch('webhooks/{id}', [WebhooksController::class, 'update']);
            Route::delete('webhooks/{id}', [WebhooksController::class, 'destroy']);
            Route::post('webhooks/{id}/test', [WebhooksController::class, 'test']);
            Route::post('webhooks/{id}/deliveries/{deliveryId}/resend', [WebhookDeliveriesController::class, 'resend']);
        });
    });
