<?php

use App\Enums\MetricsStatus;
use App\Enums\Platform;
use App\Enums\PostStatus;
use App\Mcp\Servers\ShoutrrrServer;
use App\Mcp\Tools\GetAccountAnalyticsTool;
use App\Mcp\Tools\GetAnalyticsSummaryTool;
use App\Mcp\Tools\GetBestPostingTimesTool;
use App\Mcp\Tools\GetPostMetricsTool;
use App\Mcp\Tools\ListPostAnalyticsTool;
use App\Models\ConnectedAccount;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\User;
use App\Models\Workspace;
use App\Support\InstanceSettings;

/**
 * @return array{0: User, 1: Workspace, 2: ConnectedAccount, 3: Post}
 */
function analyticsToolsActor(): array
{
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $user->forceFill(['current_workspace_id' => $workspace->id])->save();
    bindTokenToWorkspace($user, $workspace);

    $account = ConnectedAccount::factory()->for($workspace)->create(['platform' => Platform::X->value]);
    $post = Post::factory()->for($workspace)->create([
        'status' => PostStatus::Published->value,
        'published_at' => now()->subDays(2),
    ]);
    PostTarget::factory()->for($post)->create([
        'connected_account_id' => $account->id,
        'platform' => Platform::X->value,
        'likes' => 4,
        'metrics_status' => MetricsStatus::Ok->value,
    ]);

    return [$user, $workspace, $account, $post];
}

test('analytics tools return schema-conformant output', function (): void {
    [$user, , $account, $post] = analyticsToolsActor();

    $calls = [
        [GetAnalyticsSummaryTool::class, ['days' => 30]],
        [GetAccountAnalyticsTool::class, []],
        [GetAccountAnalyticsTool::class, ['account_id' => $account->id]],
        [ListPostAnalyticsTool::class, []],
        [GetPostMetricsTool::class, ['post_id' => $post->id]],
        [GetBestPostingTimesTool::class, []],
    ];

    foreach ($calls as [$class, $arguments]) {
        $content = structuredContentOf(ShoutrrrServer::actingAs($user)->tool($class, $arguments)->assertOk());

        expectMatchesSchema(app($class)->toArray()['outputSchema'], $content, $class);
    }
});

test('list_post_analytics paginates and serialises published_at', function (): void {
    [$user, $workspace, $account] = analyticsToolsActor();
    foreach ([3, 4] as $daysAgo) {
        $post = Post::factory()->for($workspace)->create(['status' => PostStatus::Published->value, 'published_at' => now()->subDays($daysAgo)]);
        PostTarget::factory()->for($post)->create(['connected_account_id' => $account->id, 'platform' => Platform::X->value]);
    }

    $first = structuredContentOf(ShoutrrrServer::actingAs($user)->tool(ListPostAnalyticsTool::class, ['limit' => 2])->assertOk());

    expect($first['window']['timezone'])->toBe(config('app.timezone'))
        ->and($first['data'])->toHaveCount(2)
        ->and($first['has_more'])->toBeTrue()
        ->and($first['data'][0]['published_at'])->toBeString()
        ->and($first['next_cursor'])->toBeString();

    $second = structuredContentOf(ShoutrrrServer::actingAs($user)->tool(ListPostAnalyticsTool::class, ['limit' => 2, 'cursor' => $first['next_cursor']])->assertOk());

    expect($second['data'])->toHaveCount(1)->and($second['has_more'])->toBeFalse();
});

test('get_post_metrics errors for another workspace post', function (): void {
    [$user] = analyticsToolsActor();
    $foreign = Post::factory()->for(Workspace::factory()->create())->create();

    ShoutrrrServer::actingAs($user)->tool(GetPostMetricsTool::class, ['post_id' => $foreign->id])->assertHasErrors();
});

test('analytics tools are hidden when metrics are disabled', function (): void {
    [$user] = analyticsToolsActor();
    $tools = [GetAnalyticsSummaryTool::class, GetAccountAnalyticsTool::class, ListPostAnalyticsTool::class, GetPostMetricsTool::class, GetBestPostingTimesTool::class];

    ShoutrrrServer::actingAs($user)->tools()->assertRegistered($tools);

    app(InstanceSettings::class)->update(['metrics_enabled' => false]);

    ShoutrrrServer::actingAs($user)->tools()->assertNotRegistered($tools);
});
