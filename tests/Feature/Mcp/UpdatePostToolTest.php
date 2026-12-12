<?php

use App\Enums\Platform;
use App\Mcp\Servers\ShoutrrrServer;
use App\Mcp\Tools\UpdatePostTool;
use App\Models\ConnectedAccount;
use App\Models\Post;
use App\Models\User;
use App\Models\Workspace;

test('update_post edits a draft', function (): void {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $user->forceFill(['current_workspace_id' => $workspace->id])->save();
    bindTokenToWorkspace($user, $workspace);

    $post = Post::factory()->for($workspace)->create(['base_text' => 'old']);

    $response = ShoutrrrServer::actingAs($user)->tool(UpdatePostTool::class, [
        'post_id' => $post->id,
        'base_text' => 'new text',
        'destination' => ['kind' => 'all'],
    ]);

    $response->assertOk()->assertSee('new text');
    expect($post->fresh()->base_text)->toBe('new text');
});

test('update_post reports a stale write conflict', function (): void {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $user->forceFill(['current_workspace_id' => $workspace->id])->save();
    bindTokenToWorkspace($user, $workspace);

    $post = Post::factory()->for($workspace)->create(['base_text' => 'old']);

    $response = ShoutrrrServer::actingAs($user)->tool(UpdatePostTool::class, [
        'post_id' => $post->id,
        'base_text' => 'new',
        'destination' => ['kind' => 'all'],
        'expected_updated_at' => '2000-01-01T00:00:00+00:00', // wrong → stale
    ]);

    $response->assertHasErrors();
});

test('update_post sets different text per account and X photo tags', function (): void {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $user->forceFill(['current_workspace_id' => $workspace->id])->save();
    bindTokenToWorkspace($user, $workspace);
    $x = ConnectedAccount::factory()->for($workspace)->create(['platform' => Platform::X]);
    ConnectedAccount::factory()->for($workspace)->create(['platform' => Platform::LinkedIn]);
    $post = Post::factory()->for($workspace)->create(['base_text' => 'old']);

    ShoutrrrServer::actingAs($user)->tool(UpdatePostTool::class, [
        'post_id' => $post->id,
        'base_text' => 'The long LinkedIn version',
        'destination' => ['kind' => 'all'],
        'targets' => [[
            'connected_account_id' => $x->id,
            'content_override' => ['text' => 'Short for X'],
            'tagged_handles' => ['@sam'],
        ]],
    ])->assertOk();

    $targets = $post->fresh('targets')->targets->keyBy('connected_account_id');
    expect($targets)->toHaveCount(2)
        ->and($targets[$x->id]->tagged_users)->toBe([['handle' => 'sam', 'id' => null]])
        ->and(json_encode($targets[$x->id]->content_override))->toContain('Short for X');
});

test('update_post declares every input it accepts', function (): void {
    $schema = (new UpdatePostTool)->toArray()['inputSchema']['properties'];

    expect($schema)->toHaveKeys(['segments', 'targets', 'media_ids', 'mentions'])
        ->and($schema['targets']['items']['properties'])->toHaveKeys(['connected_account_id', 'content_override', 'auto_split', 'tagged_handles']);
});

test('update_post keeps saved mentions unless they are sent', function (): void {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $user->forceFill(['current_workspace_id' => $workspace->id])->save();
    bindTokenToWorkspace($user, $workspace);
    $mentions = [['id' => 'm1', 'label' => 'Gov', 'handles' => ['x' => '@gov']]];
    $post = Post::factory()->for($workspace)->create(['mentions' => $mentions]);
    $update = fn (array $extra = []) => ShoutrrrServer::actingAs($user)->tool(UpdatePostTool::class, [
        'post_id' => $post->id, 'base_text' => 'hi {{mention:m1}}', 'destination' => ['kind' => 'all'], ...$extra,
    ])->assertOk();

    $update();
    expect($post->fresh()->mentions)->toBe($mentions);

    $update(['mentions' => []]);
    expect($post->fresh()->mentions)->toBe([]);
});
