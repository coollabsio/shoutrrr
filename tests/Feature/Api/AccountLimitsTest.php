<?php

use App\Enums\Platform;
use App\Mcp\Servers\ShoutrrrServer;
use App\Mcp\Tools\ListConnectedAccountsTool;
use App\Models\ConnectedAccount;
use App\Models\User;
use App\Models\Workspace;
use App\Support\AccountLimits;

test('connected accounts expose effective limits', function (): void {
    [, $workspace, $token] = issuedKey('read');
    ConnectedAccount::factory()->for($workspace)->create(['platform' => Platform::Instagram->value]);

    $this->withToken($token)->getJson('/api/v1/connected-accounts')
        ->assertOk()
        ->assertJsonPath('data.0.limits.requires_media', true)
        ->assertJsonPath('data.0.limits.formats', ['feed', 'reels', 'story'])
        ->assertJsonPath('data.0.limits.max_text_length', Platform::Instagram->maxLength())
        ->assertJsonPath('data.0.limits.max_media', Platform::Instagram->maxMedia())
        ->assertJsonPath('data.0.limits.combines_video_and_images', Platform::Instagram->combinesVideoAndImages());
});

test('an X premium account reports its longer text and video limits', function (): void {
    $account = ConnectedAccount::factory()->create([
        'platform' => Platform::X->value,
        'capabilities' => [
            'x_premium' => true,
            'max_text_length' => 25_000,
            'max_video_duration_seconds' => 14_400,
            'x_subscription_tier' => 'premium',
        ],
    ]);

    $limits = AccountLimits::for($account);

    expect($limits['max_text_length'])->toBe(25_000)
        ->and($limits['max_video_duration_seconds'])->toBe(14_400)
        ->and($limits['formats'])->toBe(['feed']);
});

test('a free X account reports the standard limit', function (): void {
    $account = ConnectedAccount::factory()->create([
        'platform' => Platform::X->value,
        'capabilities' => ['max_text_length' => 25_000],
    ]);

    expect(AccountLimits::for($account)['max_text_length'])->toBe(Platform::X->maxLength());
});

test('list_connected_accounts includes limits', function (): void {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $user->forceFill(['current_workspace_id' => $workspace->id])->save();
    bindTokenToWorkspace($user, $workspace);
    ConnectedAccount::factory()->for($workspace)->create(['platform' => Platform::Bluesky->value]);

    ShoutrrrServer::actingAs($user)->tool(ListConnectedAccountsTool::class, [])
        ->assertOk()
        ->assertSee('max_text_length')
        ->assertSee('allows_gif_with_other_media');
});
