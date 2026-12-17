<?php

use App\Enums\MetricsStatus;
use App\Enums\Platform;
use App\Models\AccountMetric;
use App\Models\ConnectedAccount;
use App\Models\PostTarget;

test('account has many metric snapshots', function () {
    $account = ConnectedAccount::factory()->create();
    AccountMetric::factory()->for($account, 'account')->create(['followers' => 42]);

    expect($account->metrics)->toHaveCount(1);
    expect($account->metrics->first()->followers)->toBe(42);
});

test('post target casts metrics columns', function () {
    $target = PostTarget::factory()->create([
        'likes' => 5,
        'metrics_status' => MetricsStatus::Ok->value,
    ]);

    expect($target->refresh()->likes)->toBe(5);
    expect($target->metrics_status)->toBe(MetricsStatus::Ok);
});

test('the shares migration moves Facebook counts out of reposts and back', function () {
    $facebook = PostTarget::factory()->create(['platform' => Platform::Facebook, 'shares' => 4]);
    $other = PostTarget::factory()->create(['platform' => Platform::Bluesky, 'reposts' => 2]);
    $migration = require database_path('migrations/2026_12_13_000000_add_shares_and_saves_to_metrics.php');

    $migration->down();
    expect($facebook->refresh()->reposts)->toBe(4);

    $migration->up();
    expect([$facebook->refresh()->reposts, $facebook->shares])->toBe([0, 4]);
    expect($other->refresh()->reposts)->toBe(2);
});
