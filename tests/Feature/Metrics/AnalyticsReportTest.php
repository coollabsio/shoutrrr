<?php

use App\Enums\MetricsStatus;
use App\Enums\PostStatus;
use App\Enums\WorkspaceRole;
use App\Models\AccountMetric;
use App\Models\ConnectedAccount;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\PostTargetMetric;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMembership;
use App\Services\Analytics\AnalyticsReport;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Date;

beforeEach(function (): void {
    $this->workspace = Workspace::factory()->create();
    $this->user = User::factory()->create(['current_workspace_id' => $this->workspace->id]);
    WorkspaceMembership::factory()->create([
        'workspace_id' => $this->workspace->id,
        'user_id' => $this->user->id,
        'role' => WorkspaceRole::Owner,
    ]);
    Context::add('workspace_id', $this->workspace->id);
});

function publishedPost(object $test, mixed $publishedAt, ?ConnectedAccount $account = null): Post
{
    $post = Post::factory()->create([
        'workspace_id' => $test->workspace->id,
        'author_id' => $test->user->id,
        'status' => PostStatus::Published->value,
        'published_at' => $publishedAt,
    ]);
    PostTarget::factory()->create([
        'post_id' => $post->id,
        'connected_account_id' => ($account ?? ConnectedAccount::factory()->for($test->workspace)->create())->id,
        'likes' => 5,
        'comments' => 2,
        'reposts' => 1,
        'metrics_status' => MetricsStatus::Ok->value,
    ]);

    return $post;
}

test('payload matches what the analytics page renders', function (): void {
    $accounts = ConnectedAccount::factory()->for($this->workspace)->count(2)->create();
    foreach ($accounts as $account) {
        AccountMetric::factory()->create(['connected_account_id' => $account->id, 'captured_at' => Date::now()->subDays(5), 'followers' => 100]);
        AccountMetric::factory()->create(['connected_account_id' => $account->id, 'captured_at' => Date::now()->subDay(), 'followers' => 120]);
    }
    foreach ([3, 2, 1] as $daysAgo) {
        publishedPost($this, Date::now()->subDays($daysAgo), $accounts[0]);
    }

    $props = null;
    $this->actingAs($this->user)
        ->get(route('analytics.index'))
        ->assertOk()
        ->assertInertia(function ($page) use (&$props): void {
            $props = $page->toArray()['props'];
        });

    $payload = json_decode(json_encode(app(AnalyticsReport::class)->payload(90)), true);

    expect($payload['accounts'])->toHaveCount(2)
        ->and($payload['accounts'])->toEqual($props['accounts'])
        ->and($payload['posts'])->toEqual($props['posts'])
        ->and($payload['summary'])->toEqual($props['summary'])
        ->and($payload['comparison'])->toEqual($props['comparison']);
});

test('post performance pages by published_at then id', function (): void {
    $tied = Date::now()->subDays(2)->startOfSecond();
    $posts = [
        publishedPost($this, $tied),
        publishedPost($this, $tied),
        publishedPost($this, Date::now()->subDays(3)),
        publishedPost($this, Date::now()->subDay()),
    ];

    $report = app(AnalyticsReport::class);
    $seen = [];
    $cursor = null;
    do {
        $page = $report->postPerformance(90, null, $cursor, 2);
        $seen = [...$seen, ...collect($page->items())->pluck('id')->all()];
        $cursor = $page->nextCursor()?->encode();
    } while ($cursor !== null);

    $expected = collect($posts)->sort(function (Post $a, Post $b): int {
        return [$b->published_at, $b->id] <=> [$a->published_at, $a->id];
    })->pluck('id')->values()->all();

    expect($seen)->toHaveCount(4)
        ->and($seen)->toBe(array_values(array_unique($seen)))
        ->and($seen)->toBe($expected);
});

test('post metrics include history oldest first', function (): void {
    $post = publishedPost($this, Date::now()->subDay());
    $target = $post->targets()->first();
    PostTargetMetric::factory()->create(['post_target_id' => $target->id, 'captured_at' => Date::now()->subHour(), 'likes' => 9, 'comments' => 3, 'reposts' => 2, 'impressions' => 90]);
    PostTargetMetric::factory()->create(['post_target_id' => $target->id, 'captured_at' => Date::now()->subHours(5), 'likes' => 4, 'comments' => 1, 'reposts' => 0, 'impressions' => 40]);

    $result = app(AnalyticsReport::class)->postMetrics($post);

    expect($result)->toHaveCount(1)
        ->and($result[0]['id'])->toBe($target->id)
        ->and(array_column($result[0]['history'], 'likes'))->toBe([4, 9])
        ->and($result[0]['history'][1])->toMatchArray(['likes' => 9, 'comments' => 3, 'reposts' => 2, 'impressions' => 90]);
});

test('clampDays bounds input', function (): void {
    $report = app(AnalyticsReport::class);

    expect($report->clampDays(null))->toBe(90)
        ->and($report->clampDays(1))->toBe(7)
        ->and($report->clampDays(999))->toBe(365);
});

test('account-filtered post performance sums only that accounts engagement', function (): void {
    $mine = ConnectedAccount::factory()->for($this->workspace)->create();
    $other = ConnectedAccount::factory()->for($this->workspace)->create();
    $post = publishedPost($this, Date::now()->subDay(), $mine);
    PostTarget::factory()->create([
        'post_id' => $post->id,
        'connected_account_id' => $other->id,
        'likes' => 100,
        'comments' => 10,
        'reposts' => 1,
        'metrics_status' => MetricsStatus::Ok->value,
    ]);

    $report = app(AnalyticsReport::class);
    $filtered = $report->postPerformance(90, $mine->id, null, 10)->items()[0];
    $unfiltered = $report->postPerformance(90, null, null, 10)->items()[0];

    expect($filtered['targets'])->toHaveCount(1)
        ->and($filtered['engagement'])->toBe(8)
        ->and($unfiltered['engagement'])->toBe(119);
});
