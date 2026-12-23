<?php

declare(strict_types=1);

use App\Http\Controllers\ConnectedAccounts\BlueskyConnectionController;
use App\Http\Controllers\ConnectedAccounts\BlueskyOAuthController;
use App\Http\Controllers\ConnectedAccounts\ConnectedAccountController;
use App\Http\Controllers\ConnectedAccounts\DiscordConnectionController;
use App\Http\Controllers\ConnectedAccounts\LinkedInPageConnectionController;
use App\Http\Controllers\ConnectedAccounts\LinkedInPageOAuthController;
use App\Http\Controllers\ConnectedAccounts\MetaConnectionController;
use App\Http\Controllers\ConnectedAccounts\OAuthConnectionController;
use App\Http\Controllers\ConnectedAccounts\TikTokCreatorInfoController;
use App\Http\Controllers\OAuth\BlueskyClientMetadataController;
use App\Models\ConnectedAccount;
use App\Support\UuidKey;
use Illuminate\Support\Facades\Route;

Route::get('oauth/bluesky/client-metadata.json', BlueskyClientMetadataController::class)
    ->name('oauth.bluesky.metadata');

Route::get('oauth/bluesky/jwks.json', [BlueskyClientMetadataController::class, 'jwks'])
    ->name('oauth.bluesky.jwks');

// Route-model binding runs in SubstituteBindings, which executes before the
// appended WorkspaceMiddleware sets the workspace Context — so the model's global
// workspace scope is a no-op here. Scope the lookup to the authenticated user's
// current workspace explicitly so a foreign id 404s (rather than leaking existence).
// UuidKey: Postgres refuses a malformed id, so it must not reach the query.
Route::bind('account', fn (string $value): ConnectedAccount => UuidKey::findOrFail(ConnectedAccount::query()
    ->where('workspace_id', request()->user()?->current_workspace_id), $value));

Route::middleware(['auth', 'verified'])->group(function (): void {
    Route::get('accounts', [ConnectedAccountController::class, 'index'])->name('accounts.index');

    Route::get('accounts/connect/bluesky/oauth', [BlueskyOAuthController::class, 'redirect'])
        ->middleware('throttle:10,1')
        ->name('accounts.bluesky.oauth');

    Route::get('accounts/callback/bluesky/oauth', [BlueskyOAuthController::class, 'callback'])
        ->middleware('throttle:10,1')
        ->name('accounts.bluesky.oauth.callback');

    Route::post('accounts/connect/bluesky', [BlueskyConnectionController::class, 'store'])
        ->middleware('throttle:10,1')
        ->name('accounts.bluesky.store');

    Route::post('accounts/connect/discord', [DiscordConnectionController::class, 'store'])
        ->middleware('throttle:10,1')
        ->name('accounts.discord.store');

    // These bespoke `accounts/{connect,callback}/meta` routes must be registered
    // before the generic `{platform}` wildcard routes below — Laravel matches
    // routes in registration order, and Platform::tryFrom('meta') is null, so
    // the wildcard route's resolveOAuthPlatform() would otherwise 404 first.
    Route::get('accounts/connect/meta', [MetaConnectionController::class, 'redirect'])
        ->middleware('throttle:10,1')
        ->name('accounts.meta.redirect');

    Route::get('accounts/callback/meta', [MetaConnectionController::class, 'callback'])
        ->middleware('throttle:10,1')
        ->name('accounts.meta.callback');

    Route::post('accounts/connect/meta', [MetaConnectionController::class, 'store'])
        ->middleware('throttle:10,1')
        ->name('accounts.meta.store');

    // Same registration-order requirement as the Meta routes above: these must
    // come before the generic `{platform}` wildcard route (Platform::tryFrom
    // ('linkedin-pages') is null, so the wildcard would 404 first).
    Route::get('accounts/connect/linkedin-pages', [LinkedInPageOAuthController::class, 'redirect'])
        ->middleware('throttle:10,1')
        ->name('accounts.linkedin-pages.redirect');

    Route::get('accounts/callback/linkedin-pages', [LinkedInPageOAuthController::class, 'callback'])
        ->middleware('throttle:10,1')
        ->name('accounts.linkedin-pages.callback');

    Route::post('accounts/connect/linkedin/pages', [LinkedInPageConnectionController::class, 'store'])
        ->middleware('throttle:10,1')
        ->name('accounts.linkedin.store');

    Route::get('accounts/connect/{platform}', [OAuthConnectionController::class, 'redirect'])
        ->middleware('throttle:10,1')
        ->name('accounts.connect');

    Route::get('accounts/callback/{platform}', [OAuthConnectionController::class, 'callback'])
        ->middleware('throttle:10,1')
        ->name('accounts.callback');

    Route::post('accounts/{account}/reconnect', [ConnectedAccountController::class, 'reconnect'])
        ->middleware('throttle:10,1')
        ->name('accounts.reconnect');

    Route::post('accounts/{account}/default', [ConnectedAccountController::class, 'makeDefault'])
        ->name('accounts.default');

    Route::patch('accounts/{account}/toggle', [ConnectedAccountController::class, 'toggle'])
        ->middleware('throttle:30,1')
        ->name('accounts.toggle');

    Route::patch('accounts/{account}/auto-repost', [ConnectedAccountController::class, 'autoRepost'])
        ->middleware('throttle:30,1')
        ->name('accounts.auto-repost');

    Route::post('accounts/{account}/refresh-x-tier', [ConnectedAccountController::class, 'refreshXAccountTier'])
        ->middleware('throttle:10,1')
        ->name('accounts.refresh-x-tier');

    Route::get('accounts/{account}/tiktok/creator-info', TikTokCreatorInfoController::class)
        ->middleware('throttle:20,1')
        ->name('accounts.tiktok.creator-info');

    Route::delete('accounts/{account}', [ConnectedAccountController::class, 'destroy'])
        ->name('accounts.destroy');
});
