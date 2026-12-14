<?php

use App\Enums\PostStatus;
use App\Mcp\Servers\ShoutrrrServer;
use App\Mcp\Tools\ListPostsTool;
use App\Models\Post;
use App\Models\User;
use App\Models\Workspace;

test('list_posts returns workspace posts and filters by status', function (): void {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $user->forceFill(['current_workspace_id' => $workspace->id])->save();
    bindTokenToWorkspace($user, $workspace);

    Post::factory()->for($workspace)->create(['base_text' => 'a draft', 'status' => PostStatus::Draft->value]);
    Post::factory()->for($workspace)->create(['base_text' => 'a published', 'status' => PostStatus::Published->value]);

    $all = ShoutrrrServer::actingAs($user)->tool(ListPostsTool::class, []);
    $all->assertOk()->assertSee('a draft')->assertSee('a published');

    $draftsOnly = ShoutrrrServer::actingAs($user)->tool(ListPostsTool::class, ['status' => 'draft']);
    $draftsOnly->assertOk()->assertSee('a draft');
});

test('list_posts accepts and offers every post status', function (PostStatus $status): void {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $user->forceFill(['current_workspace_id' => $workspace->id])->save();
    bindTokenToWorkspace($user, $workspace);

    foreach (PostStatus::cases() as $each) {
        Post::factory()->for($workspace)->create(['status' => $each]);
    }

    $found = structuredContentOf(ShoutrrrServer::actingAs($user)->tool(ListPostsTool::class, ['status' => $status->value])->assertOk());

    expect(array_column($found['data'], 'status'))->toBe([$status->value])
        ->and((new ListPostsTool)->toArray()['inputSchema']['properties']['status']['enum'])->toContain($status->value);
})->with(PostStatus::cases());

test('list_posts filters by q as a case-insensitive substring match', function (): void {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $user->forceFill(['current_workspace_id' => $workspace->id])->save();
    bindTokenToWorkspace($user, $workspace);

    Post::factory()->for($workspace)->create(['base_text' => 'Launch announcement']);
    Post::factory()->for($workspace)->create(['base_text' => 'weekly recap']);

    $matches = ShoutrrrServer::actingAs($user)->tool(ListPostsTool::class, ['q' => 'LAUNCH']);
    $matches->assertOk()->assertSee('Launch announcement')->assertDontSee('weekly recap');
});

test('list_posts paginates with a cursor', function (): void {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $user->forceFill(['current_workspace_id' => $workspace->id])->save();
    bindTokenToWorkspace($user, $workspace);
    Post::factory()->for($workspace)->count(3)->create();

    $first = structuredContentOf(ShoutrrrServer::actingAs($user)->tool(ListPostsTool::class, ['limit' => 2])->assertOk());

    expect($first['data'])->toHaveCount(2)
        ->and($first['has_more'])->toBeTrue()
        ->and($first['next_cursor'])->toBeString();

    $second = structuredContentOf(ShoutrrrServer::actingAs($user)->tool(ListPostsTool::class, ['limit' => 2, 'cursor' => $first['next_cursor']])->assertOk());

    expect($second['data'])->toHaveCount(1)
        ->and($second['has_more'])->toBeFalse()
        ->and($second['next_cursor'])->toBeNull()
        ->and(array_intersect(array_column($first['data'], 'id'), array_column($second['data'], 'id')))->toBeEmpty();
});
