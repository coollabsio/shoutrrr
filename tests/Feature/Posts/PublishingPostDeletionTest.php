<?php

declare(strict_types=1);

use App\Enums\PostStatus;
use App\Enums\PostTargetStatus;
use App\Jobs\DeletePostTarget;
use App\Mcp\Servers\ShoutrrrServer;
use App\Mcp\Tools\DeletePostTool;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\Queue;

beforeEach(fn () => Queue::fake());

/**
 * A post mid-publish: one account already has it (a thread, so only remote_ids
 * is set), another is still waiting for its job.
 *
 * @return array{0: Post, 1: PostTarget, 2: PostTarget}
 */
function postMidPublish(User $user, Workspace $workspace): array
{
    $post = Post::factory()->for($workspace)->create(['author_id' => $user->id, 'status' => PostStatus::Publishing]);
    $live = addPublishableTarget($post);
    $live->update(['status' => PostTargetStatus::Published, 'remote_ids' => ['live-1', 'live-2']]);
    $waiting = addPublishableTarget($post);

    return [$post, $live, $waiting];
}

/** @param array{0: Post, 1: PostTarget, 2: PostTarget} $publishing */
function expectRemoteCleanup(array $publishing): void
{
    [$post, $live, $waiting] = $publishing;

    expect($post->fresh()?->status)->toBe(PostStatus::Deleted)
        ->and($live->fresh()?->status)->toBe(PostTargetStatus::Deleting)
        ->and($waiting->fresh()?->status)->toBe(PostTargetStatus::Deleted);
    Queue::assertPushed(DeletePostTarget::class, 1);
    Queue::assertPushed(DeletePostTarget::class, fn (DeletePostTarget $job): bool => $job->target->is($live));
}

test('REST deletes a post that is publishing from the accounts that already have it', function (): void {
    [$user, $workspace, $token] = issuedKey();
    $publishing = postMidPublish($user, $workspace);

    $this->withToken($token)->deleteJson("/api/v1/posts/{$publishing[0]->id}")
        ->assertOk()
        ->assertJsonPath('remote', true);

    expectRemoteCleanup($publishing);
});

test('MCP deletes a post that is publishing from the accounts that already have it', function (): void {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $user->forceFill(['current_workspace_id' => $workspace->id])->save();
    bindTokenToWorkspace($user, $workspace);
    $publishing = postMidPublish($user, $workspace);

    ShoutrrrServer::actingAs($user)
        ->tool(DeletePostTool::class, ['post_id' => $publishing[0]->id, 'confirm' => true])
        ->assertHasNoErrors();

    expectRemoteCleanup($publishing);
});

test('the web deletes a post that is publishing from the accounts that already have it', function (): void {
    [$user, $workspace] = ownerActingIn();
    $publishing = postMidPublish($user, $workspace);

    $this->delete("/posts/{$publishing[0]->id}")->assertRedirect();

    expectRemoteCleanup($publishing);
});
