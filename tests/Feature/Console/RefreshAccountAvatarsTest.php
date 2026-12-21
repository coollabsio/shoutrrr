<?php

use App\Enums\Platform;
use App\Models\ConnectedAccount;
use App\Models\ConnectedAccountSecret;
use Illuminate\Support\Facades\Http;

function avatarAccount(Platform $platform, array $attributes = []): ConnectedAccount
{
    $account = ConnectedAccount::factory()->create([
        'platform' => $platform->value,
        'remote_account_id' => '123',
        'avatar_url' => 'https://old.example/a.jpg',
        'token_expires_at' => null,
        ...$attributes,
    ]);
    ConnectedAccountSecret::factory()->create(['connected_account_id' => $account->id, 'access_token' => 'tok', 'refresh_token' => 'r']);

    return $account;
}

test('it replaces expired Instagram, Threads and LinkedIn Page picture links', function () {
    $instagram = avatarAccount(Platform::Instagram);
    $threads = avatarAccount(Platform::Threads, ['token_expires_at' => now()->addDays(30)]);
    $page = avatarAccount(Platform::LinkedIn, ['capabilities' => ['linkedin_account_type' => 'organization'], 'token_expires_at' => now()->addDays(30)]);

    Http::fake([
        'graph.facebook.com/*' => Http::response(['profile_picture_url' => 'https://cdn.example/ig.jpg']),
        'graph.threads.net/*' => Http::response(['threads_profile_picture_url' => 'https://cdn.example/th.jpg']),
        'api.linkedin.com/rest/organizations/*' => Http::response(['logoV2' => ['original' => 'urn:li:digitalmediaAsset:LOGO1']]),
        'api.linkedin.com/rest/images/urn%3Ali%3Aimage%3ALOGO1' => Http::response(['downloadUrl' => 'https://cdn.example/li.png']),
    ]);

    $this->artisan('accounts:refresh-avatars')->assertSuccessful();

    expect($instagram->fresh()->avatar_url)->toBe('https://cdn.example/ig.jpg')
        ->and($threads->fresh()->avatar_url)->toBe('https://cdn.example/th.jpg')
        ->and($page->fresh()->avatar_url)->toBe('https://cdn.example/li.png');
});

test('it keeps the current picture when the platform call fails, and skips other platforms', function () {
    $instagram = avatarAccount(Platform::Instagram);
    $bluesky = avatarAccount(Platform::Bluesky);

    Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['code' => 190]], 400)]);

    $this->artisan('accounts:refresh-avatars')->assertSuccessful();

    expect($instagram->fresh()->avatar_url)->toBe('https://old.example/a.jpg')
        ->and($bluesky->fresh()->avatar_url)->toBe('https://old.example/a.jpg');
    Http::assertSentCount(1);
});

test('it leaves personal LinkedIn profiles, disabled accounts and accounts without a token alone', function () {
    $profile = avatarAccount(Platform::LinkedIn, ['capabilities' => ['linkedin_account_type' => 'person']]);
    $disabled = avatarAccount(Platform::Instagram, ['disabled_at' => now()]);

    Http::fake();

    $this->artisan('accounts:refresh-avatars')->assertSuccessful();

    Http::assertNothingSent();
    expect($profile->fresh()->avatar_url)->toBe('https://old.example/a.jpg')
        ->and($disabled->fresh()->avatar_url)->toBe('https://old.example/a.jpg');
});
