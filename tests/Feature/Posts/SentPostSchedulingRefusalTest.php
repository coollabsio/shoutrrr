<?php

declare(strict_types=1);

use App\Enums\PostStatus;
use App\Mcp\Servers\ShoutrrrServer;
use App\Mcp\Tools\QueuePostTool;
use App\Mcp\Tools\SchedulePostTool;
use App\Models\Post;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\Queue;

beforeEach(fn () => Queue::fake());

const SENT_POST_SCHEDULE_REFUSAL = 'Only drafts, scheduled and missed posts can be scheduled or queued.';

/** A post that has been sent, or is being sent, with an account that would otherwise accept it. */
function sentPost(User $user, Workspace $workspace, PostStatus $status): Post
{
    $post = Post::factory()->for($workspace)->create(['author_id' => $user->id, 'status' => $status, 'scheduled_at' => null]);
    addPublishableTarget($post);

    return $post;
}

function expectUnchanged(Post $post, PostStatus $status): void
{
    expect($post->fresh()->status)->toBe($status)
        ->and($post->fresh()->scheduled_at)->toBeNull();
}

dataset('sent statuses', [
    'publishing' => [PostStatus::Publishing],
    'published' => [PostStatus::Published],
    'partial' => [PostStatus::Partial],
    'failed' => [PostStatus::Failed],
]);

dataset('ways to schedule a post', [
    'schedule' => ['schedule', ['scheduled_at' => '2030-01-01T09:00:00+00:00']],
    // Unscheduling would turn a sent post back into an editable draft.
    'unschedule' => ['schedule', ['scheduled_at' => null]],
    'queue' => ['queue', []],
]);

test('the web refuses to schedule a post that was sent', function (PostStatus $status, string $action, array $body): void {
    $post = sentPost(...ownerActingIn(), status: $status);

    $this->json($action === 'schedule' ? 'PUT' : 'POST', "/posts/{$post->id}/{$action}", $body)
        ->assertStatus(409)
        ->assertJsonPath('message', SENT_POST_SCHEDULE_REFUSAL);

    expectUnchanged($post, $status);
})->with('sent statuses')->with('ways to schedule a post');

test('REST refuses to schedule a post that was sent', function (PostStatus $status, string $action, array $body): void {
    [$user, $workspace, $token] = issuedKey();
    $post = sentPost($user, $workspace, $status);

    $this->withToken($token)->postJson("/api/v1/posts/{$post->id}/{$action}", $body)
        ->assertStatus(409)
        ->assertJsonPath('message', SENT_POST_SCHEDULE_REFUSAL)
        ->assertJsonPath('post.status', $status->value);

    expectUnchanged($post, $status);
})->with('sent statuses')->with('ways to schedule a post');

test('MCP refuses to schedule a post that was sent', function (PostStatus $status, string $action, array $body): void {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $user->forceFill(['current_workspace_id' => $workspace->id])->save();
    bindTokenToWorkspace($user, $workspace);
    $post = sentPost($user, $workspace, $status);

    ShoutrrrServer::actingAs($user)
        ->tool($action === 'schedule' ? SchedulePostTool::class : QueuePostTool::class, ['post_id' => $post->id, ...$body])
        ->assertHasErrors([SENT_POST_SCHEDULE_REFUSAL]);

    expectUnchanged($post, $status);
})->with('sent statuses')->with('ways to schedule a post');

test('a missed post can still be scheduled again', function (): void {
    [$user, $workspace, $token] = issuedKey();
    $post = sentPost($user, $workspace, PostStatus::Missed);

    $this->withToken($token)->postJson("/api/v1/posts/{$post->id}/schedule", ['scheduled_at' => '2030-01-01T09:00:00+00:00'])
        ->assertOk()
        ->assertJsonPath('post.status', 'scheduled');
});
