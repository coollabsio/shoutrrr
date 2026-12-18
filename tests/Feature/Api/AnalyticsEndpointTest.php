<?php

use App\Enums\MetricsStatus;
use App\Enums\Platform;
use App\Enums\PostStatus;
use App\Models\ConnectedAccount;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\Workspace;
use App\Services\Analytics\AnalyticsReport;
use App\Support\InstanceSettings;
use Illuminate\Pagination\Cursor;

function analyticsApiPublishedPost(Workspace $workspace, ConnectedAccount $account, string $publishedAt, int $likes = 5): Post
{
    $post = Post::factory()->for($workspace)->create([
        'status' => PostStatus::Published->value,
        'published_at' => $publishedAt,
    ]);
    PostTarget::factory()->for($post)->create([
        'connected_account_id' => $account->id,
        'platform' => $account->platform->value,
        'likes' => $likes,
        'metrics_status' => MetricsStatus::Ok->value,
    ]);

    return $post;
}

test('summary returns window and the page numbers', function (): void {
    [, $workspace, $token] = issuedKey('read');
    $account = ConnectedAccount::factory()->for($workspace)->create(['platform' => Platform::X->value]);
    analyticsApiPublishedPost($workspace, $account, now()->subDays(2)->toDateTimeString());

    $response = $this->withToken($token)->getJson('/api/v1/analytics/summary?days=30')->assertOk();

    $expected = app(AnalyticsReport::class)->payload(30);

    expect($response->json('window.days'))->toBe(30)
        ->and($response->json('window.timezone'))->toBe(config('app.timezone'))
        ->and($response->json('summary'))->toEqual($expected['summary'])
        ->and($response->json('comparison'))->toEqual($expected['comparison']);
});

test('summary clamps days', function (): void {
    [, , $token] = issuedKey('read');

    $this->withToken($token)->getJson('/api/v1/analytics/summary?days=1')->assertOk()->assertJsonPath('window.days', 7);
});

test('accounts lists accounts and filters by account_id', function (): void {
    [, $workspace, $token] = issuedKey('read');
    $a = ConnectedAccount::factory()->for($workspace)->create(['platform' => Platform::X->value]);
    ConnectedAccount::factory()->for($workspace)->create(['platform' => Platform::X->value]);

    $this->withToken($token)->getJson('/api/v1/analytics/accounts')->assertOk()->assertJsonCount(2, 'data');
    $this->withToken($token)->getJson("/api/v1/analytics/accounts?account_id={$a->id}")
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $a->id);
});

test('posts paginates with next_cursor', function (): void {
    [, $workspace, $token] = issuedKey('read');
    $account = ConnectedAccount::factory()->for($workspace)->create(['platform' => Platform::X->value]);
    foreach ([1, 2, 3] as $daysAgo) {
        analyticsApiPublishedPost($workspace, $account, now()->subDays($daysAgo)->toDateTimeString());
    }

    $first = $this->withToken($token)->getJson('/api/v1/analytics/posts?limit=2')->assertOk();

    expect($first->json('window.timezone'))->toBe(config('app.timezone'))
        ->and($first->json('data'))->toHaveCount(2)
        ->and($first->json('has_more'))->toBeTrue()
        ->and($first->json('data.0.published_at'))->toBeString()
        ->and($first->json('data.0.targets'))->toHaveCount(1);

    $second = $this->withToken($token)->getJson('/api/v1/analytics/posts?limit=2&cursor='.$first->json('next_cursor'))->assertOk();

    expect($second->json('data'))->toHaveCount(1)
        ->and($second->json('has_more'))->toBeFalse()
        ->and($second->json('next_cursor'))->toBeNull();
});

test('posts rejects a cursor it did not issue with 422', function (): void {
    [, , $token] = issuedKey('read');
    $conversationsCursor = (new Cursor(['last_message_at' => now()->toDateTimeString(), 'id' => fake()->uuid()]))->encode();
    $garbageValue = (new Cursor(['published_at' => 'yesterday-ish', 'id' => fake()->uuid()]))->encode();
    $ownCursor = (new Cursor(['published_at' => now()->toDateTimeString(), 'id' => fake()->uuid()]))->encode();

    foreach (['not-a-cursor', $conversationsCursor, $garbageValue] as $cursor) {
        $this->withToken($token)->getJson('/api/v1/analytics/posts?cursor='.$cursor)
            ->assertUnprocessable()->assertJsonValidationErrors(['cursor' => 'This cursor was not issued by this list.']);
    }

    $this->withToken($token)->getJson('/api/v1/analytics/posts?cursor='.$ownCursor)->assertOk();
});

test('best times returns the computed shape', function (): void {
    [, , $token] = issuedKey('read');

    $this->withToken($token)->getJson('/api/v1/analytics/best-times')
        ->assertOk()
        ->assertJsonStructure(['timezone', 'days', 'enough_data', 'sample_size', 'top', 'grid']);
});

test('post metrics returns targets with history', function (): void {
    [, $workspace, $token] = issuedKey('read');
    $account = ConnectedAccount::factory()->for($workspace)->create(['platform' => Platform::X->value]);
    $post = analyticsApiPublishedPost($workspace, $account, now()->subDay()->toDateTimeString());

    $this->withToken($token)->getJson("/api/v1/posts/{$post->id}/metrics")
        ->assertOk()
        ->assertJsonPath('post_id', $post->id)
        ->assertJsonCount(1, 'targets')
        ->assertJsonStructure(['targets' => [['id', 'likes', 'history']]]);
});

test('post metrics for another workspace post is 404', function (): void {
    [, , $token] = issuedKey('read');
    $foreign = Post::factory()->for(Workspace::factory()->create())->create();

    $this->withToken($token)->getJson("/api/v1/posts/{$foreign->id}/metrics")->assertNotFound();
});

test('analytics endpoints 404 when metrics are disabled', function (): void {
    [, $workspace, $token] = issuedKey('read');
    $post = Post::factory()->for($workspace)->create();
    app(InstanceSettings::class)->update(['metrics_enabled' => false]);

    foreach (['analytics/summary', 'analytics/accounts', 'analytics/posts', 'analytics/best-times', "posts/{$post->id}/metrics"] as $path) {
        $this->withToken($token)->getJson("/api/v1/{$path}")->assertNotFound()
            ->assertJsonPath('message', 'Analytics are disabled on this instance.');
    }
});
