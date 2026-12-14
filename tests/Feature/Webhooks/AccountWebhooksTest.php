<?php

declare(strict_types=1);

use App\Enums\ConnectedAccountStatus;
use App\Enums\Platform;
use App\Exceptions\TokenRefreshException;
use App\Jobs\DeliverWebhook;
use App\Models\ConnectedAccount;
use App\Models\ConnectedAccountSecret;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Notifications\AccountNeedsAttentionNotification;
use App\Services\Publishing\TokenManager;
use App\Services\Webhooks\WebhookDispatcher;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    Notification::fake();
    Queue::fake([DeliverWebhook::class]);
});

/** Flip an account the way the token refresh does. */
function flipAccount(ConnectedAccount $account, string $reason = 'HTTP 400: invalid_grant'): void
{
    $account->forceFill([
        'status' => ConnectedAccountStatus::NeedsAttention->value,
        'refresh_failed_at' => Date::now(),
        'refresh_failure_reason' => $reason,
    ])->save();
}

test('flipping to needs attention fires once with the reason', function (): void {
    $account = ConnectedAccount::factory()->create();
    Webhook::factory()->create(['workspace_id' => $account->workspace_id]);
    Webhook::factory()->create();

    flipAccount($account);
    flipAccount($account, 'HTTP 400: invalid_grant again');
    $account->fresh()->update(['handle' => '@renamed']);

    $body = webhookBody(WebhookDelivery::query()->sole());
    expect($body['type'])->toBe('account.needs_attention')
        ->and($body['workspace_id'])->toBe($account->workspace_id)
        ->and($body['data']['status'])->toBe('needs_attention')
        ->and($body['data']['reason'])->toBe('HTTP 400: invalid_grant');

    $account->update(['status' => ConnectedAccountStatus::Active]);
    expect(WebhookDelivery::query()->count())->toBe(1);

    flipAccount($account);
    expect(WebhookDelivery::query()->count())->toBe(2);
});

test('the account data matches GET /connected-accounts', function (): void {
    [, $workspace, $token] = issuedKey();
    Webhook::factory()->for($workspace)->create();
    $account = ConnectedAccount::factory()->for($workspace)->create([
        'platform' => Platform::X,
        'token_expires_at' => now()->addDay(),
        'capabilities' => ['x_subscription_tier' => 'premium', 'max_text_length' => 25000],
    ]);
    ConnectedAccountSecret::factory()->create(['connected_account_id' => $account->id, 'access_token' => 'private-token']);
    $account->load('secret');

    flipAccount($account);

    $delivery = WebhookDelivery::query()->sole();
    $listed = $this->withToken($token)->getJson('/api/v1/connected-accounts')->assertSuccessful()->json('data.0');
    expect(Arr::except(webhookBody($delivery)['data'], 'reason'))->toBe($listed)
        ->and($listed['limits']['max_text_length'])->toBe(25000)
        ->and($delivery->body)->not->toContain('private-token');
});

test('a block page that repeats the token reaches neither the stored reason nor the webhook', function (): void {
    $account = ConnectedAccount::factory()->create(['platform' => Platform::Threads, 'token_expires_at' => now()->subMinute()]);
    ConnectedAccountSecret::factory()->create(['connected_account_id' => $account->id, 'access_token' => 'private-token']);
    Webhook::factory()->create(['workspace_id' => $account->workspace_id]);
    Http::fake(['graph.threads.net/*' => Http::response('<html>Blocked: /refresh_access_token?access_token=private-token</html>', 403)]);

    expect(fn () => app(TokenManager::class)->fresh($account))
        ->toThrow(TokenRefreshException::class, 'Threads token refresh failed: HTTP 403');

    $delivery = WebhookDelivery::query()->sole();
    expect($account->fresh()->refresh_failure_reason)->toBe('Threads token refresh failed: HTTP 403')
        ->and(webhookBody($delivery)['data']['reason'])->toBe('Threads token refresh failed: HTTP 403')
        ->and($delivery->body)->not->toContain('private-token');
});

test('an account flipped inside a transaction is sent as it was, after the commit', function (): void {
    $account = ConnectedAccount::factory()->create(['handle' => '@before']);
    $undone = ConnectedAccount::factory()->create(['workspace_id' => $account->workspace_id]);
    Webhook::factory()->create(['workspace_id' => $account->workspace_id]);

    DB::transaction(function () use ($account): void {
        flipAccount($account);
        $account->handle = '@unsaved';
        expect(WebhookDelivery::query()->count())->toBe(0);
    });
    rescue(fn () => DB::transaction(function () use ($undone): void {
        flipAccount($undone);
        throw new RuntimeException('undo');
    }), report: false);

    expect(webhookBody(WebhookDelivery::query()->sole())['data'])
        ->toMatchArray(['id' => $account->id, 'handle' => '@before']);
});

test('a throwing webhook layer still flips the account and notifies', function (): void {
    Exceptions::fake();
    $account = ConnectedAccount::factory()->create();
    Webhook::factory()->create(['workspace_id' => $account->workspace_id]);
    app()->bind(WebhookDispatcher::class, fn () => throw new RuntimeException('webhooks are broken'));

    flipAccount($account);

    expect($account->fresh()->status)->toBe(ConnectedAccountStatus::NeedsAttention)
        ->and($account->fresh()->refresh_failure_reason)->toBe('HTTP 400: invalid_grant')
        ->and(WebhookDelivery::query()->count())->toBe(0);
    Notification::assertSentTo([$account->workspace->owner, $account->connectedBy], AccountNeedsAttentionNotification::class);
    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'webhooks are broken');
    Exceptions::assertReportedCount(1);
});
