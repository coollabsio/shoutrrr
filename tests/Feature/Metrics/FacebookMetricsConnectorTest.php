<?php

use App\Enums\MetricsStatus;
use App\Enums\Platform;
use App\Models\ConnectedAccount;
use App\Models\PostTarget;
use App\Services\Metrics\Connectors\FacebookMetricsConnector;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->connector = app(FacebookMetricsConnector::class);
});

test('fetchPost maps counts and insights impressions to ok', function () {
    Http::fake([
        'graph.facebook.com/*/insights*' => Http::response([
            'data' => [['name' => 'post_impressions', 'period' => 'lifetime', 'values' => [['value' => 250]]]],
        ]),
        'graph.facebook.com/*' => Http::response([
            'id' => '123_456',
            'likes' => ['summary' => ['total_count' => 9]],
            'comments' => ['summary' => ['total_count' => 3]],
            'shares' => ['count' => 2],
        ]),
    ]);

    $account = ConnectedAccount::factory()->create(['platform' => Platform::Facebook]);
    $target = PostTarget::factory()->create(['platform' => Platform::Facebook, 'remote_id' => '123_456']);

    $r = $this->connector->fetchPost($account, $target, ['access_token' => 't']);

    expect($r->isOk())->toBeTrue();
    expect($r->likes)->toBe(9);
    expect($r->comments)->toBe(3);
    expect($r->reposts)->toBe(2);
    expect($r->impressions)->toBe(250);
});

test('fetchPost returns ok with null impressions when insights call fails', function () {
    Http::fake([
        'graph.facebook.com/*/insights*' => Http::response(['error' => ['message' => 'unsupported']], 400),
        'graph.facebook.com/*' => Http::response([
            'id' => '123_456',
            'likes' => ['summary' => ['total_count' => 1]],
            'comments' => ['summary' => ['total_count' => 0]],
            'shares' => ['count' => 0],
        ]),
    ]);

    $account = ConnectedAccount::factory()->create(['platform' => Platform::Facebook]);
    $target = PostTarget::factory()->create(['platform' => Platform::Facebook, 'remote_id' => '123_456']);

    $r = $this->connector->fetchPost($account, $target, ['access_token' => 't']);

    expect($r->isOk())->toBeTrue();
    expect($r->likes)->toBe(1);
    expect($r->impressions)->toBeNull();
});

test('fetchPost reads a video without the shares field it does not have', function (array $insights, int $views, int $shares) {
    Http::fake([
        'graph.facebook.com/*/video_insights*' => Http::response(['data' => collect($insights)
            ->map(fn (mixed $value, string $name): array => ['name' => $name, 'values' => [['value' => $value]]])
            ->values()->all()]),
        'graph.facebook.com/*shares*' => Http::response(['error' => ['message' => '(#100) Tried accessing nonexisting field (shares)']], 400),
        'graph.facebook.com/*' => Http::response([
            'likes' => ['summary' => ['total_count' => 4]],
            'comments' => ['summary' => ['total_count' => 1]],
        ]),
    ]);

    $account = ConnectedAccount::factory()->create(['platform' => Platform::Facebook]);
    $target = PostTarget::factory()->create(['platform' => Platform::Facebook, 'remote_id' => '999']);

    $r = $this->connector->fetchPost($account, $target, ['access_token' => 't']);

    expect($r->isOk())->toBeTrue();
    expect([$r->likes, $r->comments, $r->reposts, $r->impressions])->toBe([4, 1, $shares, $views]);
})->with([
    'reel' => [['fb_reels_total_plays' => 30, 'post_video_social_actions' => ['SHARE' => 2]], 30, 2],
    'ordinary video, never shared' => [['total_video_views' => 12], 12, 0],
]);

test('fetchPost keeps a video share count when its insights call fails', function () {
    Http::fake([
        'graph.facebook.com/*/video_insights*' => Http::response([], 500),
        'graph.facebook.com/*shares*' => Http::response(['error' => ['message' => '(#100) Tried accessing nonexisting field (shares)']], 400),
        'graph.facebook.com/*' => Http::response(['likes' => ['summary' => ['total_count' => 4]]]),
    ]);

    $account = ConnectedAccount::factory()->create(['platform' => Platform::Facebook]);
    $target = PostTarget::factory()->create(['platform' => Platform::Facebook, 'remote_id' => '999', 'reposts' => 5]);

    expect($this->connector->fetchPost($account, $target, ['access_token' => 't'])->reposts)->toBe(5);
});

test('another 400 on counts is still a failure', function () {
    Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => '(#100) Invalid parameter']], 400)]);

    $account = ConnectedAccount::factory()->create(['platform' => Platform::Facebook]);
    $target = PostTarget::factory()->create(['platform' => Platform::Facebook, 'remote_id' => '123_456']);

    expect($this->connector->fetchPost($account, $target, ['access_token' => 't'])->status)
        ->toBe(MetricsStatus::Failed);
});

test('429 on counts maps to rate limited', function () {
    Http::fake(['graph.facebook.com/*' => Http::response([], 429)]);

    $account = ConnectedAccount::factory()->create(['platform' => Platform::Facebook]);
    $target = PostTarget::factory()->create(['platform' => Platform::Facebook, 'remote_id' => '123_456']);

    expect($this->connector->fetchPost($account, $target, ['access_token' => 't'])->status)
        ->toBe(MetricsStatus::RateLimited);
});

test('fetchAccount maps followers_count', function () {
    Http::fake(['graph.facebook.com/*' => Http::response(['id' => '123', 'followers_count' => 42])]);

    $account = ConnectedAccount::factory()->create(['platform' => Platform::Facebook, 'remote_account_id' => '123']);

    $r = $this->connector->fetchAccount($account, ['access_token' => 't']);

    expect($r->isOk())->toBeTrue();
    expect($r->followers)->toBe(42);
});
