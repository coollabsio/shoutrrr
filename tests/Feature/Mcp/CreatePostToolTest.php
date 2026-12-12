<?php

use App\Enums\PostStatus;
use App\Mcp\Servers\ShoutrrrServer;
use App\Mcp\Tools\CreatePostTool;
use App\Mcp\Tools\DuplicatePostTool;
use App\Models\Post;
use App\Models\User;
use App\Models\Workspace;

test('create_post creates a draft in the bound workspace', function (): void {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $user->forceFill(['current_workspace_id' => $workspace->id])->save();
    bindTokenToWorkspace($user, $workspace);

    $response = ShoutrrrServer::actingAs($user)->tool(CreatePostTool::class, [
        'base_text' => 'my first draft',
        'destination' => ['kind' => 'all'],
    ]);

    $response->assertOk()->assertSee('my first draft');
    expect(Post::query()->where('workspace_id', $workspace->id)->where('base_text', 'my first draft')->exists())->toBeTrue();
});

test('create_post keeps the first comment', function (): void {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $user->forceFill(['current_workspace_id' => $workspace->id])->save();
    bindTokenToWorkspace($user, $workspace);

    ShoutrrrServer::actingAs($user)->tool(CreatePostTool::class, [
        'base_text' => 'with a comment',
        'destination' => ['kind' => 'all'],
        'first_comment' => 'the link',
    ])->assertOk();

    expect(Post::query()->where('workspace_id', $workspace->id)->value('first_comment'))->toBe('the link');
});

test('duplicate_post copies a published post into a new draft', function (): void {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $user->forceFill(['current_workspace_id' => $workspace->id])->save();
    bindTokenToWorkspace($user, $workspace);
    $post = Post::factory()->for($workspace)->create(['base_text' => 'evergreen', 'status' => PostStatus::Published->value]);

    ShoutrrrServer::actingAs($user)->tool(DuplicatePostTool::class, ['post_id' => $post->id])
        ->assertOk()->assertSee('evergreen');

    expect(Post::query()->where('workspace_id', $workspace->id)->where('status', PostStatus::Draft->value)->count())->toBe(1);
});

test('duplicate_post refuses a draft and a post from another workspace', function (): void {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $user->forceFill(['current_workspace_id' => $workspace->id])->save();
    bindTokenToWorkspace($user, $workspace);
    $draft = Post::factory()->for($workspace)->create(['status' => PostStatus::Draft->value]);
    $foreign = Post::factory()->for(Workspace::factory())->create(['status' => PostStatus::Published->value]);

    ShoutrrrServer::actingAs($user)->tool(DuplicatePostTool::class, ['post_id' => $draft->id])->assertHasErrors();
    ShoutrrrServer::actingAs($user)->tool(DuplicatePostTool::class, ['post_id' => $foreign->id])->assertHasErrors();

    expect(Post::query()->withoutGlobalScopes()->count())->toBe(2);
});
