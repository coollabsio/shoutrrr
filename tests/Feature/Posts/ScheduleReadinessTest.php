<?php

use App\Enums\PostStatus;
use App\Enums\WorkspaceRole;
use App\Models\Post;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMembership;

/**
 * @return array{0: User, 1: Workspace}
 */
function readinessMember(): array
{
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create(['owner_id' => $user->id]);
    WorkspaceMembership::factory()->create([
        'workspace_id' => $workspace->id,
        'user_id' => $user->id,
        'role' => WorkspaceRole::Member,
    ]);
    $user->forceFill(['current_workspace_id' => $workspace->id])->save();
    test()->actingAs($user);

    return [$user, $workspace];
}

test('web schedule returns 409 with blocked for a non-publishable post', function (): void {
    [, $workspace] = readinessMember();
    $post = Post::factory()->create(['workspace_id' => $workspace->id, 'status' => PostStatus::Draft]);

    test()->putJson("/posts/{$post->id}/schedule", ['scheduled_at' => '2030-01-01T09:00:00+00:00'])
        ->assertStatus(409)
        ->assertJsonPath('issues', ['no_targets'])
        ->assertJsonPath('blocked', []);

    expect($post->fresh()->status)->toBe(PostStatus::Draft);
});

test('web unschedule is never blocked by readiness', function (): void {
    [, $workspace] = readinessMember();
    $post = Post::factory()->create([
        'workspace_id' => $workspace->id,
        'status' => PostStatus::Scheduled,
        'scheduled_at' => '2030-01-01T09:00:00+00:00',
    ]);

    test()->putJson("/posts/{$post->id}/schedule", ['scheduled_at' => null])->assertOk();

    expect($post->fresh()->status)->toBe(PostStatus::Draft);
});

test('web queue returns 409 with blocked for a non-publishable post', function (): void {
    [, $workspace] = readinessMember();
    $post = Post::factory()->create(['workspace_id' => $workspace->id, 'status' => PostStatus::Draft]);

    test()->postJson("/posts/{$post->id}/queue")
        ->assertStatus(409)
        ->assertJsonPath('issues', ['no_targets']);
});

test('web schedule still works for a publishable post', function (): void {
    [, $workspace] = readinessMember();
    $post = Post::factory()->create(['workspace_id' => $workspace->id, 'status' => PostStatus::Draft]);
    addPublishableTarget($post);

    test()->putJson("/posts/{$post->id}/schedule", ['scheduled_at' => '2030-01-01T09:00:00+00:00'])
        ->assertOk()
        ->assertJsonPath('post.status', 'scheduled');
});
