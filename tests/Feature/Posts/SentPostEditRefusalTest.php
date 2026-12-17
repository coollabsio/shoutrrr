<?php

declare(strict_types=1);

use App\Enums\PostStatus;
use App\Mcp\Servers\ShoutrrrServer;
use App\Mcp\Tools\RemovePostMediaTool;
use App\Mcp\Tools\UpdatePostTool;
use App\Models\Post;
use App\Models\PostMedia;
use App\Models\PostTarget;
use App\Models\PostTargetReply;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\DB;

const SENT_POST_EDIT_REFUSAL = 'Only drafts and scheduled posts can be edited.';

dataset('statuses that cannot be edited', [
    'publishing' => [PostStatus::Publishing],
    'published' => [PostStatus::Published],
    'partial' => [PostStatus::Partial],
    'failed' => [PostStatus::Failed],
    'missed' => [PostStatus::Missed],
]);

/** A sent post whose only target holds the live copy, and the account an edit would move it to. */
function sentPostWithLiveTarget(User $user, Workspace $workspace, PostStatus $status): PostTarget
{
    $post = Post::factory()->for($workspace)->create(['author_id' => $user->id, 'status' => $status, 'segments' => ['original']]);
    $target = addPublishableTarget($post, 'original');
    $target->update(['remote_id' => 'live-1']);

    return $target;
}

function expectLiveTargetKept(PostTarget $target): void
{
    expect($target->fresh())->not->toBeNull()
        ->and($target->post()->sole()->segments)->toBe(['original'])
        ->and(PostTarget::query()->where('post_id', $target->post_id)->count())->toBe(1);
}

test('REST refuses to edit a post that is not a draft or scheduled', function (PostStatus $status): void {
    [$user, $workspace, $token] = issuedKey();
    $target = sentPostWithLiveTarget($user, $workspace, $status);

    $this->withToken($token)->patchJson("/api/v1/posts/{$target->post_id}", ['base_text' => 'rewritten', 'destination' => ['kind' => 'all']])
        ->assertStatus(409)
        ->assertJsonPath('message', SENT_POST_EDIT_REFUSAL);

    expectLiveTargetKept($target);
})->with('statuses that cannot be edited');

test('MCP refuses to edit a post that is not a draft or scheduled', function (PostStatus $status): void {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $user->forceFill(['current_workspace_id' => $workspace->id])->save();
    bindTokenToWorkspace($user, $workspace);
    $target = sentPostWithLiveTarget($user, $workspace, $status);

    ShoutrrrServer::actingAs($user)
        ->tool(UpdatePostTool::class, ['post_id' => $target->post_id, 'base_text' => 'rewritten', 'destination' => ['kind' => 'all']])
        ->assertHasErrors([SENT_POST_EDIT_REFUSAL]);

    expectLiveTargetKept($target);
})->with('statuses that cannot be edited');

test('the web refuses to save a post that is not a draft or scheduled, and sends back the current post', function (PostStatus $status): void {
    [$user, $workspace] = ownerActingIn();
    $target = sentPostWithLiveTarget($user, $workspace, $status);

    $this->putJson("/posts/{$target->post_id}", ['segments' => ['rewritten'], 'destination' => ['kind' => 'all']])
        ->assertStatus(409)
        ->assertJsonPath('message', SENT_POST_EDIT_REFUSAL)
        ->assertJsonPath('post.id', $target->post_id);

    expectLiveTargetKept($target);
})->with('statuses that cannot be edited');

test('REST and MCP refuse to remove media from a post that was sent', function (): void {
    [$user, $workspace, $token] = issuedKey();
    $user->forceFill(['current_workspace_id' => $workspace->id])->save();
    bindTokenToWorkspace($user, $workspace);
    $post = Post::factory()->for($workspace)->create(['author_id' => $user->id, 'status' => PostStatus::Published]);
    [$first, $second] = PostMedia::factory()->for($workspace)->count(2)->create(['post_id' => $post->id]);

    $this->withToken($token)->deleteJson("/api/v1/media/{$first->id}")
        ->assertStatus(409)
        ->assertJsonPath('message', SENT_POST_EDIT_REFUSAL);
    ShoutrrrServer::actingAs($user)
        ->tool(RemovePostMediaTool::class, ['media_id' => $second->id])
        ->assertHasErrors([SENT_POST_EDIT_REFUSAL]);

    expect(PostMedia::query()->whereKey([$first->id, $second->id])->count())->toBe(2);
});

test('REST and MCP refuse to remove media a reply was sent with', function (): void {
    [$user, $workspace, $token] = issuedKey();
    $user->forceFill(['current_workspace_id' => $workspace->id])->save();
    bindTokenToWorkspace($user, $workspace);
    $reply = PostTargetReply::factory()->create();
    [$first, $second] = PostMedia::factory()->for($workspace)->count(2)->create(['post_target_reply_id' => $reply->id]);

    $this->withToken($token)->deleteJson("/api/v1/media/{$first->id}")
        ->assertStatus(409)
        ->assertJsonPath('message', 'This media was sent with a reply or message and can no longer be removed.');
    ShoutrrrServer::actingAs($user)
        ->tool(RemovePostMediaTool::class, ['media_id' => $second->id])
        ->assertHasErrors(['This media was sent with a reply or message and can no longer be removed.']);

    expect(PostMedia::query()->whereKey([$first->id, $second->id])->count())->toBe(2);
});

test('the web refuses to remove media from a post that was sent', function (): void {
    [$user, $workspace] = ownerActingIn();
    $post = Post::factory()->for($workspace)->create(['author_id' => $user->id, 'status' => PostStatus::Published]);
    $media = PostMedia::factory()->for($workspace)->create(['post_id' => $post->id]);

    $this->deleteJson("/posts/{$post->id}/media/{$media->id}")
        ->assertStatus(409)
        ->assertJsonPath('message', SENT_POST_EDIT_REFUSAL);

    expect($media->fresh())->not->toBeNull();
});

test('the web removes media only through the post it belongs to', function (): void {
    [$user, $workspace] = ownerActingIn();
    [$draft, $other] = Post::factory()->for($workspace)->count(2)->create(['author_id' => $user->id]);
    $media = PostMedia::factory()->for($workspace)->create(['post_id' => $other->id]);

    $this->deleteJson("/posts/{$draft->id}/media/{$media->id}")->assertNotFound();
    $this->deleteJson("/posts/{$other->id}/media/{$media->id}")->assertOk();

    expect($media->fresh())->toBeNull();
});

test('removing media locks its post before deciding, so a publish cannot start in between', function (): void {
    $post = Post::factory()->create();
    $media = PostMedia::factory()->for($post->workspace)->create(['post_id' => $post->id]);

    DB::enableQueryLog();
    expect($media->removeUnlessRefused($post->id))->toBeNull();
    $statements = array_map(fn (array $query): string => unquotedSql($query['query']), DB::getQueryLog());

    // SQLite can't wait for a lock once a transaction has read, so the lock is the first statement.
    expect($statements[0])->toStartWith('update posts')
        ->and($media->fresh())->toBeNull();
});

test('media attached to another post since it was checked is not removed', function (): void {
    $post = Post::factory()->create();
    $media = PostMedia::factory()->for($post->workspace)->create(['post_id' => $post->id]);

    expect($media->removeUnlessRefused(null))->toBe(PostMedia::CHANGED_REFUSAL)
        ->and($media->fresh())->not->toBeNull();
});
