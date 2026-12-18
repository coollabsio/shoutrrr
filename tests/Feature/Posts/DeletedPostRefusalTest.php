<?php

declare(strict_types=1);

use App\Enums\PostStatus;
use App\Enums\PostTargetStatus;
use App\Jobs\PublishPostTarget;
use App\Mcp\Servers\ShoutrrrServer;
use App\Mcp\Tools\PublishPostTool;
use App\Mcp\Tools\QueuePostTool;
use App\Mcp\Tools\RetryPostTargetTool;
use App\Mcp\Tools\SchedulePostTool;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\Queue;

beforeEach(fn () => Queue::fake());

/** A deleted post with one account that never got it, so nothing but its status stops it from publishing. */
function deletedPostTarget(User $user, Workspace $workspace): PostTarget
{
    $post = Post::factory()->for($workspace)->create(['author_id' => $user->id, 'status' => PostStatus::Deleted, 'deleted_at' => now()]);
    $target = addPublishableTarget($post);
    $target->update(['status' => PostTargetStatus::Failed]);

    return $target;
}

function expectStillDeleted(PostTarget $target): void
{
    expect($target->post()->sole()->status)->toBe(PostStatus::Deleted)
        ->and($target->post()->sole()->scheduled_at)->toBeNull()
        ->and($target->fresh()->status)->toBe(PostTargetStatus::Failed);
    Queue::assertNotPushed(PublishPostTarget::class);
}

dataset('ways to send a post', [
    'publish' => ['publish', []],
    'schedule' => ['schedule', ['scheduled_at' => '2030-01-01T09:00:00+00:00']],
    // Unscheduling makes the post a draft, which would bring it back.
    'unschedule' => ['schedule', ['scheduled_at' => null]],
    'queue' => ['queue', []],
    'retry' => ['retry', []],
]);

test('the web does not find a deleted post', function (string $action, array $body): void {
    $target = deletedPostTarget(...ownerActingIn());
    $path = $action === 'retry' ? "targets/{$target->id}/retry" : $action;

    $this->json($action === 'schedule' ? 'PUT' : 'POST', "/posts/{$target->post_id}/{$path}", $body)
        ->assertNotFound();

    expectStillDeleted($target);
})->with('ways to send a post');

test('REST refuses a deleted post', function (string $action, array $body): void {
    [$user, $workspace, $token] = issuedKey();
    $target = deletedPostTarget($user, $workspace);
    $path = $action === 'retry' ? "targets/{$target->id}/retry" : $action;

    $this->withToken($token)->postJson("/api/v1/posts/{$target->post_id}/{$path}", $body)
        ->assertStatus(409)
        ->assertJsonPath('message', 'This post was deleted.')
        ->assertJsonPath('post.id', $target->post_id)
        ->assertJsonPath('post.status', 'deleted')
        ->assertJsonStructure(['post' => ['readiness']]);

    expectStillDeleted($target);
})->with('ways to send a post');

test('MCP refuses a deleted post', function (string $action, array $body): void {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $user->forceFill(['current_workspace_id' => $workspace->id])->save();
    bindTokenToWorkspace($user, $workspace);
    $target = deletedPostTarget($user, $workspace);
    $tool = match ($action) {
        'publish' => PublishPostTool::class,
        'schedule' => SchedulePostTool::class,
        'queue' => QueuePostTool::class,
        'retry' => RetryPostTargetTool::class,
    };

    ShoutrrrServer::actingAs($user)
        ->tool($tool, ['post_id' => $target->post_id, 'target_id' => $target->id, 'confirm' => true, ...$body])
        ->assertHasErrors(['This post was deleted.']);

    expectStillDeleted($target);
})->with('ways to send a post');
