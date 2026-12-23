<?php

use App\Enums\PostStatus;
use App\Mcp\Servers\ShoutrrrServer;
use App\Mcp\Tools\CreateShareLinkTool;
use App\Mcp\Tools\DeleteAccountSetTool;
use App\Mcp\Tools\DeleteShareTool;
use App\Mcp\Tools\QueuePostTool;
use App\Mcp\Tools\RemovePostMediaTool;
use App\Mcp\Tools\SchedulePostTool;
use App\Mcp\Tools\UpdateAccountSetTool;
use App\Mcp\Tools\UpdatePostTool;
use App\Models\AccountSet;
use App\Models\Post;
use App\Models\PostMedia;
use App\Models\PostShare;
use App\Models\User;
use App\Models\Workspace;

/**
 * A user still bound to the workspace (a member, so bindWorkspace passes) whose
 * role no longer grants workspace.read, so every policy check denies them.
 *
 * @return array{0: User, 1: Workspace}
 */
function unauthorizedMember(): array
{
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $user->forceFill(['current_workspace_id' => $workspace->id])->save();
    bindTokenToWorkspace($user, $workspace);
    config(['kit.workspaces.roles.member.permissions' => []]);

    return [$user, $workspace];
}

test('a member without post rights cannot schedule, queue or update a post', function (): void {
    [$user, $workspace] = unauthorizedMember();
    $post = Post::factory()->for($workspace)->create(['base_text' => 'before']);
    addPublishableTarget($post);

    ShoutrrrServer::actingAs($user)->tool(SchedulePostTool::class, ['post_id' => $post->id, 'scheduled_at' => now()->addDay()->toIso8601String()])->assertHasErrors();
    ShoutrrrServer::actingAs($user)->tool(QueuePostTool::class, ['post_id' => $post->id])->assertHasErrors();
    ShoutrrrServer::actingAs($user)->tool(UpdatePostTool::class, ['post_id' => $post->id, 'base_text' => 'after', 'destination' => ['kind' => 'all']])->assertHasErrors();

    $post->refresh();
    expect($post->status)->toBe(PostStatus::Draft)
        ->and($post->base_text)->toBe('before');
});

test('a member without post rights cannot remove post media', function (): void {
    [$user, $workspace] = unauthorizedMember();
    $post = Post::factory()->for($workspace)->create();
    $media = PostMedia::factory()->for($workspace)->create(['post_id' => $post->id]);

    ShoutrrrServer::actingAs($user)->tool(RemovePostMediaTool::class, ['media_id' => $media->id])->assertHasErrors();

    expect(PostMedia::query()->whereKey($media->id)->exists())->toBeTrue();
});

test('a member without rights cannot change or delete an account set', function (): void {
    [$user, $workspace] = unauthorizedMember();
    $set = AccountSet::factory()->for($workspace)->create(['name' => 'Team']);

    ShoutrrrServer::actingAs($user)->tool(UpdateAccountSetTool::class, ['account_set_id' => $set->id, 'name' => 'Renamed'])->assertHasErrors();
    ShoutrrrServer::actingAs($user)->tool(DeleteAccountSetTool::class, ['account_set_id' => $set->id, 'confirm' => true])->assertHasErrors();

    expect($set->fresh()?->name)->toBe('Team');
});

test('a member without post rights cannot create or revoke share links', function (): void {
    [$user, $workspace] = unauthorizedMember();
    $post = Post::factory()->for($workspace)->create();
    $share = PostShare::factory()->for($post)->create();

    ShoutrrrServer::actingAs($user)->tool(CreateShareLinkTool::class, ['post_id' => $post->id])->assertHasErrors();
    ShoutrrrServer::actingAs($user)->tool(DeleteShareTool::class, ['post_id' => $post->id, 'share_id' => $share->id, 'confirm' => true])->assertHasErrors();

    expect(PostShare::query()->where('post_id', $post->id)->count())->toBe(1)
        ->and($share->fresh()->revoked_at)->toBeNull();
});
