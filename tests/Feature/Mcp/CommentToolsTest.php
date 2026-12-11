<?php

use App\Dto\Engagement\ReplyActionResult;
use App\Dto\Engagement\ReplyPostResult;
use App\Enums\McpAccess;
use App\Enums\Platform;
use App\Enums\ReplyStatus;
use App\Mcp\Servers\ShoutrrrServer;
use App\Mcp\Tools\ArchiveCommentThreadTool;
use App\Mcp\Tools\DeleteCommentReplyTool;
use App\Mcp\Tools\GetCommentThreadTool;
use App\Mcp\Tools\LikeCommentTool;
use App\Mcp\Tools\ListCommentThreadsTool;
use App\Mcp\Tools\MarkAllCommentsReadTool;
use App\Mcp\Tools\MarkCommentThreadReadTool;
use App\Mcp\Tools\ReplyToCommentTool;
use App\Mcp\Tools\UnlikeCommentTool;
use App\Models\ConnectedAccount;
use App\Models\ConnectedAccountSecret;
use App\Models\Post;
use App\Models\PostMedia;
use App\Models\PostTarget;
use App\Models\PostTargetReply;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Engagement\Contracts\EngagementConnector;
use App\Services\Engagement\EngagementConnectorRegistry;
use App\Support\InstanceSettings;
use Illuminate\Support\Facades\Exceptions;
use Mockery\MockInterface;

/**
 * @return array{0: User, 1: Workspace, 2: PostTargetReply}
 */
function commentToolsActor(McpAccess $access = McpAccess::Full): array
{
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $user->forceFill(['current_workspace_id' => $workspace->id])->save();
    bindTokenToWorkspace($user, $workspace, $access);

    $account = ConnectedAccount::factory()->create([
        'workspace_id' => $workspace->id,
        'platform' => Platform::X,
        'token_expires_at' => now()->addHour(),
    ]);
    ConnectedAccountSecret::factory()->create(['connected_account_id' => $account->id, 'access_token' => 'tok']);
    $post = Post::factory()->create(['workspace_id' => $workspace->id]);
    $target = PostTarget::factory()->for($post)->for($account, 'account')->create(['platform' => Platform::X, 'remote_id' => 'post-900']);
    $comment = PostTargetReply::factory()->for($target, 'target')->create([
        'workspace_id' => $workspace->id,
        'platform' => Platform::X,
        'remote_reply_id' => '900',
        'parent_remote_id' => 'post-900',
        'conversation_remote_id' => '900',
        'remote_created_at' => now()->subHours(2),
        'status' => ReplyStatus::Pending,
        'read_at' => null,
    ]);

    return [$user, $workspace, $comment];
}

function commentToolsConnector(): MockInterface
{
    $connector = Mockery::mock(EngagementConnector::class);
    $registry = Mockery::mock(EngagementConnectorRegistry::class);
    $registry->shouldReceive('for')->andReturn($connector);
    app()->instance(EngagementConnectorRegistry::class, $registry);

    return $connector;
}

test('reply_to_comment refuses without confirm and never calls the connector', function (): void {
    [$user, , $comment] = commentToolsActor();
    commentToolsConnector()->shouldNotReceive('postReply');

    ShoutrrrServer::actingAs($user)->tool(ReplyToCommentTool::class, ['comment_id' => $comment->id, 'text' => 'thanks'])
        ->assertHasErrors(['This will publicly reply as @', 'on X to '.$comment->author_handle, '"thanks" with 0 media.']);

    expect(PostTargetReply::query()->where('is_ours', true)->count())->toBe(0);
});

test('the reply confirmation names each handle with a single @', function (): void {
    [$user, , $comment] = commentToolsActor();
    commentToolsConnector()->shouldNotReceive('postReply');
    $comment->target->account->forceFill(['handle' => '@brand'])->save();
    $comment->forceFill(['author_handle' => '@fan'])->save();

    ShoutrrrServer::actingAs($user)->tool(ReplyToCommentTool::class, ['comment_id' => $comment->id, 'text' => 'thanks'])
        ->assertHasErrors(['This will publicly reply as @brand on X to @fan: "thanks" with 0 media.']);
});

test('reply_to_comment reports a disabled account before asking to confirm', function (): void {
    [$user, , $comment] = commentToolsActor();
    commentToolsConnector()->shouldNotReceive('postReply');
    $comment->target->account->forceFill(['disabled_at' => now()])->save();

    ShoutrrrServer::actingAs($user)->tool(ReplyToCommentTool::class, ['comment_id' => $comment->id, 'text' => 'thanks'])
        ->assertHasErrors(['This account is disabled in the workspace. Enable it to reply.'])
        ->assertDontSee('This will publicly reply');
});

test('an unconfirmed reply does not block the confirmed call with the same key', function (): void {
    [$user, , $comment] = commentToolsActor();
    commentToolsConnector()->shouldReceive('postReply')->once()->andReturn(ReplyPostResult::ok('x-mine'));
    $args = ['comment_id' => $comment->id, 'text' => 'thanks', 'idempotency_key' => 'k1'];

    ShoutrrrServer::actingAs($user)->tool(ReplyToCommentTool::class, $args)->assertHasErrors();
    ShoutrrrServer::actingAs($user)->tool(ReplyToCommentTool::class, [...$args, 'confirm' => true])->assertOk();
});

test('reply_to_comment with confirm sends and returns the comment', function (): void {
    [$user, , $comment] = commentToolsActor();
    commentToolsConnector()->shouldReceive('postReply')->once()->andReturn(ReplyPostResult::ok('x-mine'));

    $response = ShoutrrrServer::actingAs($user)->tool(ReplyToCommentTool::class, ['comment_id' => $comment->id, 'text' => 'thanks', 'confirm' => true])->assertOk();
    $content = structuredContentOf($response);

    expect($content['status'])->toBe('sent')
        ->and($content['comment']['is_ours'])->toBeTrue()
        ->and($content['comment']['text'])->toBe('thanks');
    expectMatchesSchema(app(ReplyToCommentTool::class)->toArray()['outputSchema'], $content);
});

test('reply_to_comment validates media before any send', function (): void {
    [$user, $workspace, $comment] = commentToolsActor();
    commentToolsConnector()->shouldNotReceive('postReply');
    $foreign = PostMedia::factory()->create();
    $attached = PostMedia::factory()->create(['workspace_id' => $workspace->id, 'post_id' => $comment->target->post_id]);

    foreach ([['nope'], [$foreign->id], [$attached->id]] as $ids) {
        ShoutrrrServer::actingAs($user)->tool(ReplyToCommentTool::class, ['comment_id' => $comment->id, 'text' => 'x', 'media_ids' => $ids, 'confirm' => true])->assertHasErrors();
    }

    expect(PostTargetReply::query()->where('is_ours', true)->count())->toBe(0);
});

test('possibly-sent failure is replayed as the same error with the same idempotency_key', function (): void {
    [$user, , $comment] = commentToolsActor();
    commentToolsConnector()->shouldReceive('postReply')->once()->andReturn(ReplyPostResult::failed('timeout'));
    $args = ['comment_id' => $comment->id, 'text' => 'thanks', 'confirm' => true, 'idempotency_key' => 'k2'];

    ShoutrrrServer::actingAs($user)->tool(ReplyToCommentTool::class, $args)->assertHasErrors(['It may have gone through anyway']);
    ShoutrrrServer::actingAs($user)->tool(ReplyToCommentTool::class, $args)->assertHasErrors(['It may have gone through anyway']);
});

test('a reply the platform accepted but we could not save is replayed as an error, not re-sent', function (): void {
    Exceptions::fake();
    [$user, , $comment] = commentToolsActor();
    commentToolsConnector()->shouldReceive('postReply')->once()->andReturn(ReplyPostResult::ok('x-mine'));
    PostTargetReply::creating(fn (): never => throw new RuntimeException('database blip'));
    $args = ['comment_id' => $comment->id, 'text' => 'thanks', 'confirm' => true, 'idempotency_key' => 'k-saved'];

    ShoutrrrServer::actingAs($user)->tool(ReplyToCommentTool::class, $args)->assertHasErrors(['It may have gone through anyway']);
    ShoutrrrServer::actingAs($user)->tool(ReplyToCommentTool::class, $args)->assertHasErrors(['It may have gone through anyway']);

    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'database blip');
});

test('a definite refusal releases the key so the retry sends', function (): void {
    [$user, , $comment] = commentToolsActor();
    commentToolsConnector()->shouldReceive('postReply')->twice()->andReturn(ReplyPostResult::rateLimited('slow down'), ReplyPostResult::ok('x-mine'));
    $args = ['comment_id' => $comment->id, 'text' => 'thanks', 'confirm' => true, 'idempotency_key' => 'k3'];

    ShoutrrrServer::actingAs($user)->tool(ReplyToCommentTool::class, $args)->assertHasErrors(['slow down']);
    ShoutrrrServer::actingAs($user)->tool(ReplyToCommentTool::class, $args)->assertOk();
});

test('list and get thread return schema-conformant output and reading marks nothing read', function (): void {
    [$user, , $comment] = commentToolsActor(McpAccess::ReadOnly);

    $list = structuredContentOf(ShoutrrrServer::actingAs($user)->tool(ListCommentThreadsTool::class, [])->assertOk());
    expectMatchesSchema(app(ListCommentThreadsTool::class)->toArray()['outputSchema'], $list);
    expect($list['data'])->toHaveCount(1)->and($list['data'][0]['id'])->toBe($comment->id);

    $thread = structuredContentOf(ShoutrrrServer::actingAs($user)->tool(GetCommentThreadTool::class, ['thread_or_comment_id' => $comment->id])->assertOk());
    expectMatchesSchema(app(GetCommentThreadTool::class)->toArray()['outputSchema'], $thread);
    expect($thread['comments'])->toHaveCount(1)
        ->and($comment->fresh()->read_at)->toBeNull();
});

test('get_comment_thread errors for an unknown comment', function (): void {
    [$user] = commentToolsActor();

    ShoutrrrServer::actingAs($user)->tool(GetCommentThreadTool::class, ['thread_or_comment_id' => fake()->uuid()])->assertHasErrors();
});

test('like, unlike, delete, read and archive act through the services', function (): void {
    [$user, $workspace, $comment] = commentToolsActor();
    $connector = commentToolsConnector();
    $connector->shouldReceive('likeReply')->once()->andReturn(ReplyActionResult::ok('like-1'));
    $connector->shouldReceive('unlikeReply')->once()->andReturn(ReplyActionResult::ok());
    $connector->shouldReceive('deleteReply')->once()->andReturn(ReplyActionResult::ok());
    $ours = PostTargetReply::factory()->for($comment->target, 'target')->create([
        'workspace_id' => $workspace->id, 'platform' => Platform::X, 'is_ours' => true,
        'parent_remote_id' => '900', 'conversation_remote_id' => '900', 'remote_reply_id' => 'mine',
    ]);

    $liked = structuredContentOf(ShoutrrrServer::actingAs($user)->tool(LikeCommentTool::class, ['comment_id' => $comment->id])->assertOk());
    expect($liked['comment']['liked'])->toBeTrue();
    $unliked = structuredContentOf(ShoutrrrServer::actingAs($user)->tool(UnlikeCommentTool::class, ['comment_id' => $comment->id])->assertOk());
    expect($unliked['comment']['liked'])->toBeFalse();

    ShoutrrrServer::actingAs($user)->tool(DeleteCommentReplyTool::class, ['comment_id' => $comment->id, 'confirm' => true])->assertHasErrors(['Only your own replies']);
    ShoutrrrServer::actingAs($user)->tool(DeleteCommentReplyTool::class, ['comment_id' => $ours->id])->assertHasErrors(['This will delete your reply on X.']);
    expect(PostTargetReply::query()->find($ours->id))->not->toBeNull();
    ShoutrrrServer::actingAs($user)->tool(DeleteCommentReplyTool::class, ['comment_id' => $ours->id, 'confirm' => true])->assertOk();
    expect(PostTargetReply::query()->find($ours->id))->toBeNull();

    ShoutrrrServer::actingAs($user)->tool(MarkCommentThreadReadTool::class, ['thread_or_comment_id' => $comment->id])->assertOk();
    expect($comment->fresh()->read_at)->not->toBeNull();

    $all = structuredContentOf(ShoutrrrServer::actingAs($user)->tool(MarkAllCommentsReadTool::class, ['status' => 'unread'])->assertOk());
    expect($all['marked'])->toBe(0);

    ShoutrrrServer::actingAs($user)->tool(ArchiveCommentThreadTool::class, ['thread_or_comment_id' => $comment->id])->assertOk();
    expect($comment->fresh()->status)->toBe(ReplyStatus::Archived);
});

test('mark_all_comments_read rejects an unknown status', function (): void {
    [$user] = commentToolsActor();

    ShoutrrrServer::actingAs($user)->tool(MarkAllCommentsReadTool::class, ['status' => 'bogus'])->assertHasErrors();
});

test('write comment tools are hidden on read-only connections', function (): void {
    [$user] = commentToolsActor(McpAccess::ReadOnly);

    ShoutrrrServer::actingAs($user)->tools()
        ->assertRegistered([ListCommentThreadsTool::class, GetCommentThreadTool::class])
        ->assertNotRegistered([ReplyToCommentTool::class, LikeCommentTool::class, UnlikeCommentTool::class, DeleteCommentReplyTool::class, MarkCommentThreadReadTool::class, MarkAllCommentsReadTool::class, ArchiveCommentThreadTool::class]);
});

test('comment tools are hidden when engagement is disabled', function (): void {
    [$user] = commentToolsActor();
    $tools = [ListCommentThreadsTool::class, GetCommentThreadTool::class, ReplyToCommentTool::class, LikeCommentTool::class, UnlikeCommentTool::class, DeleteCommentReplyTool::class, MarkCommentThreadReadTool::class, MarkAllCommentsReadTool::class, ArchiveCommentThreadTool::class];

    ShoutrrrServer::actingAs($user)->tools()->assertRegistered($tools);

    app(InstanceSettings::class)->update(['engagement_enabled' => false]);

    ShoutrrrServer::actingAs($user)->tools()->assertNotRegistered($tools);
});

test('comment write tools refuse a comment from another workspace without calling the platform', function (): void {
    [$user] = commentToolsActor();
    [, , $foreign] = commentToolsActor();
    $connector = commentToolsConnector();
    $connector->shouldNotReceive('postReply');
    $connector->shouldNotReceive('likeReply');
    $connector->shouldNotReceive('deleteReply');
    $foreign->forceFill(['is_ours' => true])->save();

    ShoutrrrServer::actingAs($user)->tool(ReplyToCommentTool::class, ['comment_id' => $foreign->id, 'text' => 'hi', 'confirm' => true])
        ->assertHasErrors(['No comment with that id exists in this workspace.']);
    ShoutrrrServer::actingAs($user)->tool(LikeCommentTool::class, ['comment_id' => $foreign->id])
        ->assertHasErrors(['No comment with that id exists in this workspace.']);
    ShoutrrrServer::actingAs($user)->tool(DeleteCommentReplyTool::class, ['comment_id' => $foreign->id, 'confirm' => true])
        ->assertHasErrors(['No comment with that id exists in this workspace.']);

    expect($foreign->fresh())->not->toBeNull()
        ->and($foreign->fresh()->liked_at)->toBeNull()
        ->and(PostTargetReply::withoutGlobalScopes()->where('is_ours', true)->count())->toBe(1);
});
