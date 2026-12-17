<?php

use App\Enums\MetricsStatus;
use App\Enums\PostStatus;
use App\Enums\PostTargetStatus;
use App\Mcp\Servers\ShoutrrrServer;
use App\Mcp\Tools\GetAnalyticsTool;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\User;
use App\Models\Workspace;

function analyticsUser(): array
{
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $user->forceFill(['current_workspace_id' => $workspace->id])->save();
    bindTokenToWorkspace($user, $workspace);

    return [$user, $workspace];
}

test('get_analytics returns the workspace report and one post\'s metrics', function (): void {
    [$user, $workspace] = analyticsUser();
    $post = Post::factory()->for($workspace)->create([
        'base_text' => 'Launch day', 'status' => PostStatus::Published->value, 'published_at' => now()->subDay(),
    ]);
    PostTarget::factory()->for($post)->create([
        'status' => PostTargetStatus::Published->value, 'metrics_status' => MetricsStatus::Ok->value, 'likes' => 12,
    ]);

    ShoutrrrServer::actingAs($user)->tool(GetAnalyticsTool::class, ['days' => 30])
        ->assertOk()->assertSee('Launch day')->assertSee('"summary"');

    ShoutrrrServer::actingAs($user)->tool(GetAnalyticsTool::class, ['post_id' => $post->id])
        ->assertOk()->assertSee('"likes": 12');
});

test('get_analytics cannot read a post from another workspace', function (): void {
    [$user] = analyticsUser();
    $foreign = Post::factory()->for(Workspace::factory())->create(['status' => PostStatus::Published->value]);

    ShoutrrrServer::actingAs($user)->tool(GetAnalyticsTool::class, ['post_id' => $foreign->id])->assertHasErrors();
});

test('get_analytics is hidden when metrics are turned off', function (): void {
    [$user] = analyticsUser();
    config()->set('metrics.enabled', false);

    ShoutrrrServer::actingAs($user)->tools()->assertNotRegistered([GetAnalyticsTool::class]);
});
