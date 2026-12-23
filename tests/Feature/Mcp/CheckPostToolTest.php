<?php

use App\Mcp\Servers\ShoutrrrServer;
use App\Mcp\Tools\CheckPostTool;
use App\Mcp\Tools\GetPostTool;
use App\Models\Post;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Testing\Fluent\AssertableJson;

test('check_post returns structured readiness', function (): void {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $user->forceFill(['current_workspace_id' => $workspace->id])->save();
    bindTokenToWorkspace($user, $workspace);
    $post = Post::factory()->for($workspace)->create();

    ShoutrrrServer::actingAs($user)->tool(CheckPostTool::class, ['post_id' => $post->id])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('readiness.publishable', false)
            ->where('readiness.issues', ['no_targets'])
            ->etc());
});

test('get_post returns readiness as structured content', function (): void {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $user->forceFill(['current_workspace_id' => $workspace->id])->save();
    bindTokenToWorkspace($user, $workspace);
    $post = Post::factory()->for($workspace)->create();

    ShoutrrrServer::actingAs($user)->tool(GetPostTool::class, ['post_id' => $post->id])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('id', $post->id)
            ->where('readiness.issues', ['no_targets'])
            ->etc());
});

test('check_post errors for an unknown post', function (): void {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $user->forceFill(['current_workspace_id' => $workspace->id])->save();
    bindTokenToWorkspace($user, $workspace);

    ShoutrrrServer::actingAs($user)->tool(CheckPostTool::class, ['post_id' => 'nope'])->assertHasErrors();
});
