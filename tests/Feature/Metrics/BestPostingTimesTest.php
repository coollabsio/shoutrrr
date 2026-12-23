<?php

use App\Enums\MetricsStatus;
use App\Enums\PostStatus;
use App\Enums\PostTargetStatus;
use App\Enums\WorkspaceRole;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\ConnectedAccount;
use App\Models\Post;
use App\Models\PostingSchedule;
use App\Models\PostTarget;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMembership;
use App\Services\Analytics\BestPostingTimes;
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

function bestTimesTarget(object $test, ConnectedAccount $account, mixed $at, int $likes): PostTarget
{
    $post = Post::factory()->create([
        'workspace_id' => $test->workspace->id,
        'author_id' => $test->user->id,
        'status' => PostStatus::Published->value,
        'published_at' => $at,
    ]);

    return PostTarget::factory()->create([
        'post_id' => $post->id,
        'connected_account_id' => $account->id,
        'status' => PostTargetStatus::Published->value,
        'posted_at' => $at,
        'likes' => $likes,
        'comments' => 0,
        'reposts' => 0,
        'metrics_status' => MetricsStatus::Ok->value,
    ]);
}

function bestTimesCompute(object $test, ?string $accountId = null): array
{
    return app(BestPostingTimes::class)->compute($test->workspace->id, 365, $accountId);
}

test('ranks the slot with highest mean engagement', function (): void {
    $account = ConnectedAccount::factory()->for($this->workspace)->create();
    $base = Date::now()->subDays(20)->startOfWeek();
    // Tuesday 09:00 UTC (strong) and Wednesday 15:00 UTC (weak), 6 each.
    foreach ([0, 1, 2, 3, 4, 5] as $i) {
        bestTimesTarget($this, $account, $base->copy()->subWeeks($i)->addDay()->setTime(9, 0), 50);
        bestTimesTarget($this, $account, $base->copy()->subWeeks($i)->addDays(2)->setTime(15, 0), 5);
    }

    $result = bestTimesCompute($this);

    expect($result['enough_data'])->toBeTrue()
        ->and($result['sample_size'])->toBe(12)
        ->and($result['top'][0])->toMatchArray(['weekday' => 2, 'hour' => 9, 'posts' => 6])
        ->and($result['top'][1])->toMatchArray(['weekday' => 3, 'hour' => 15]);
});

test('buckets by local hour across DST', function (): void {
    PostingSchedule::factory()->create(['workspace_id' => $this->workspace->id, 'timezone' => 'Europe/Berlin']);
    $account = ConnectedAccount::factory()->for($this->workspace)->create();

    Date::setTestNow('2026-08-01 12:00:00');
    // 09:00 Berlin: 08:00 UTC in January (CET), 07:00 UTC in July (CEST).
    foreach (['2026-01-15 08:00:00', '2026-01-22 08:00:00', '2026-07-16 07:00:00', '2026-07-23 07:00:00'] as $utc) {
        bestTimesTarget($this, $account, Date::parse($utc, 'UTC'), 10);
    }
    // Thursdays in both: 2026-01-15 and 2026-07-16 are Thursdays.
    $cell = collect(bestTimesCompute($this)['grid'])->firstWhere(fn ($c) => $c['weekday'] === 4 && $c['hour'] === 9);
    Date::setTestNow();

    expect($cell['posts'])->toBe(4)->and($cell['score'])->not->toBeNull();
});

test('overall mode normalises per account', function (): void {
    $big = ConnectedAccount::factory()->for($this->workspace)->create();
    $small = ConnectedAccount::factory()->for($this->workspace)->create();
    $base = Date::now()->subDays(10)->startOfDay();

    // Big: avg 1000. Slot A (Mon 10:00) is 1000 (ratio 1.0).
    foreach ([0, 1, 2, 3] as $i) {
        bestTimesTarget($this, $big, $base->copy()->startOfWeek()->subWeeks($i)->setTime(10, 0), 1000);
    }
    // Small: avg ~ 7.5. Slot B (Fri 18:00) is 20 (ratio ~2.7); other slot is 3.
    foreach ([0, 1, 2] as $i) {
        bestTimesTarget($this, $small, $base->copy()->startOfWeek()->subWeeks($i)->addDays(4)->setTime(18, 0), 20);
        bestTimesTarget($this, $small, $base->copy()->startOfWeek()->subWeeks($i)->addDays(2)->setTime(6, 0), 3);
    }

    $top = bestTimesCompute($this)['top'];

    expect($top[0])->toMatchArray(['weekday' => 5, 'hour' => 18]);
});

test('too little data returns enough_data false and empty top', function (): void {
    $account = ConnectedAccount::factory()->for($this->workspace)->create();
    foreach (range(1, 9) as $i) {
        bestTimesTarget($this, $account, Date::now()->subDays(2)->setTime(9, 0), 10);
    }

    $result = bestTimesCompute($this);

    expect($result['enough_data'])->toBeFalse()
        ->and($result['sample_size'])->toBe(9)
        ->and($result['top'])->toBe([])
        ->and($result['grid'])->toHaveCount(168);
});

test('account filter uses raw engagement', function (): void {
    $a = ConnectedAccount::factory()->for($this->workspace)->create();
    $b = ConnectedAccount::factory()->for($this->workspace)->create();
    foreach (range(1, 10) as $i) {
        bestTimesTarget($this, $a, Date::now()->subDays(2)->setTime(9, 0), 40);
        bestTimesTarget($this, $b, Date::now()->subDays(2)->setTime(9, 0), 4);
    }

    $result = bestTimesCompute($this, $a->id);

    expect($result['sample_size'])->toBe(10)
        ->and($result['top'][0]['score'])->toBe(40.0);
});

test('the analytics page receives bestTimes', function (): void {
    $this->actingAs($this->user)
        ->get(route('analytics.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('bestTimes.enough_data')
            ->where('bestTimes.enough_data', false)
            ->has('bestTimes.grid', 168));
});

test('targets older than the window are never loaded', function (): void {
    $account = ConnectedAccount::factory()->for($this->workspace)->create();
    $recent = Date::now()->subDays(5);
    $old = Date::now()->subDays(60);

    bestTimesTarget($this, $account, $recent, 10);
    bestTimesTarget($this, $account, $old, 10);
    // No posted_at: the post's published_at decides.
    bestTimesTarget($this, $account, $recent, 10)->forceFill(['posted_at' => null])->save();
    bestTimesTarget($this, $account, $old, 10)->forceFill(['posted_at' => null])->save();

    $loaded = 0;
    PostTarget::retrieved(function () use (&$loaded): void {
        $loaded++;
    });

    $result = app(BestPostingTimes::class)->compute($this->workspace->id, 30, null);

    expect($loaded)->toBe(2)
        ->and($result['sample_size'])->toBe(2);
});

test('a partial reload without bestTimes does not compute it', function (): void {
    $this->mock(BestPostingTimes::class)->shouldNotReceive('compute');

    $this->actingAs($this->user)
        ->withHeaders([
            'X-Inertia' => 'true',
            'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
            'X-Inertia-Partial-Component' => 'analytics/index',
            'X-Inertia-Partial-Data' => 'rangeDays',
        ])
        ->get(route('analytics.index'))
        ->assertOk()
        ->assertJsonPath('props.rangeDays', 90)
        ->assertJsonMissingPath('props.bestTimes');
});
