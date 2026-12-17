<?php

use App\Dto\Engagement\ReplyActionResult;
use App\Dto\Engagement\ReplyPostResult;
use App\Dto\Messaging\MessageSendResult;
use App\Enums\Platform;
use App\Enums\ReplyStatus;
use App\Mcp\Servers\ShoutrrrServer;
use App\Mcp\Tools\ListConversationsTool;
use App\Mcp\Tools\ListRepliesTool;
use App\Mcp\Tools\ManageConversationTool;
use App\Mcp\Tools\ManageReplyTool;
use App\Models\ConnectedAccount;
use App\Models\ConnectedAccountSecret;
use App\Models\Conversation;
use App\Models\DirectMessage;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\PostTargetReply;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Engagement\Contracts\EngagementConnector;
use App\Services\Engagement\EngagementConnectorRegistry;
use App\Services\Messaging\Contracts\DirectMessageConnector;
use App\Services\Messaging\MessageConnectorRegistry;
use App\Support\Links;

function inboxAccount(Workspace $workspace, array $attributes = []): ConnectedAccount
{
    $account = ConnectedAccount::factory()->create([
        'workspace_id' => $workspace->id,
        'platform' => Platform::X,
        'token_expires_at' => now()->addHour(),
        ...$attributes,
    ]);
    ConnectedAccountSecret::factory()->create(['connected_account_id' => $account->id, 'access_token' => 'tok']);

    return $account;
}

function inboxReply(Workspace $workspace, array $accountAttributes = []): PostTargetReply
{
    $target = PostTarget::factory()
        ->for(Post::factory()->create(['workspace_id' => $workspace->id]))
        ->for(inboxAccount($workspace, $accountAttributes), 'account')
        ->create(['platform' => Platform::X, 'remote_id' => '500']);

    return PostTargetReply::factory()->for($target, 'target')->create([
        'workspace_id' => $workspace->id,
        'platform' => Platform::X,
        'remote_reply_id' => '900',
        'is_ours' => false,
        'text' => 'Nice post!',
    ]);
}

function inboxUser(): array
{
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $user->forceFill(['current_workspace_id' => $workspace->id])->save();
    bindTokenToWorkspace($user, $workspace);

    return [$user, $workspace];
}

test('list_replies lists the inbox and reads a thread', function (): void {
    [$user, $workspace] = inboxUser();
    $reply = inboxReply($workspace);

    ShoutrrrServer::actingAs($user)->tool(ListRepliesTool::class, [])
        ->assertOk()->assertSee('Nice post!')->assertSee('"total": 1');

    ShoutrrrServer::actingAs($user)->tool(ListRepliesTool::class, ['reply_id' => $reply->id])
        ->assertOk()->assertSee('Nice post!');
    expect($reply->fresh()->read_at)->not->toBeNull();
});

test('manage_reply sends a reply only with confirm', function (): void {
    [$user, $workspace] = inboxUser();
    $reply = inboxReply($workspace);
    $connector = Mockery::mock(EngagementConnector::class);
    $connector->shouldReceive('postReply')->once()->andReturn(ReplyPostResult::ok('901'));
    $registry = Mockery::mock(EngagementConnectorRegistry::class);
    $registry->shouldReceive('for')->andReturn($connector);
    app()->instance(EngagementConnectorRegistry::class, $registry);

    ShoutrrrServer::actingAs($user)->tool(ManageReplyTool::class, ['reply_id' => $reply->id, 'action' => 'reply', 'text' => 'Thanks'])
        ->assertHasErrors();

    ShoutrrrServer::actingAs($user)->tool(ManageReplyTool::class, ['reply_id' => $reply->id, 'action' => 'reply', 'text' => 'Thanks', 'confirm' => true])
        ->assertOk()->assertSee('Thanks');

    expect($reply->fresh()->status)->toBe(ReplyStatus::Responded);
});

test('manage_reply keeps Block links on X replies', function (): void {
    [$user, $workspace] = inboxUser();
    $reply = inboxReply($workspace, ['block_links' => true]);

    ShoutrrrServer::actingAs($user)->tool(ManageReplyTool::class, [
        'reply_id' => $reply->id, 'action' => 'reply', 'text' => 'see example.com', 'confirm' => true,
    ])->assertHasErrors([Links::BLOCKED_MESSAGE]);

    expect(PostTargetReply::query()->where('is_ours', true)->count())->toBe(0);
});

test('manage_reply likes with confirm and archives without', function (): void {
    [$user, $workspace] = inboxUser();
    $reply = inboxReply($workspace);
    $connector = Mockery::mock(EngagementConnector::class);
    $connector->shouldReceive('likeReply')->once()->andReturn(ReplyActionResult::ok('like-1'));
    $registry = Mockery::mock(EngagementConnectorRegistry::class);
    $registry->shouldReceive('for')->andReturn($connector);
    app()->instance(EngagementConnectorRegistry::class, $registry);

    ShoutrrrServer::actingAs($user)->tool(ManageReplyTool::class, ['reply_id' => $reply->id, 'action' => 'like'])->assertHasErrors();
    ShoutrrrServer::actingAs($user)->tool(ManageReplyTool::class, ['reply_id' => $reply->id, 'action' => 'like', 'confirm' => true])->assertOk();
    ShoutrrrServer::actingAs($user)->tool(ManageReplyTool::class, ['reply_id' => $reply->id, 'action' => 'archive'])->assertOk();

    expect($reply->fresh()->liked_at)->not->toBeNull()
        ->and($reply->fresh()->status)->toBe(ReplyStatus::Archived);
});

test('manage_reply refuses to delete a reply we did not write', function (): void {
    [$user, $workspace] = inboxUser();
    $reply = inboxReply($workspace);

    ShoutrrrServer::actingAs($user)->tool(ManageReplyTool::class, ['reply_id' => $reply->id, 'action' => 'delete', 'confirm' => true])
        ->assertHasErrors(['Only your own replies can be deleted.']);
    expect($reply->fresh())->not->toBeNull();
});

test('reply tools cannot reach another workspace', function (): void {
    [$user] = inboxUser();
    $foreign = inboxReply(Workspace::factory()->create());

    ShoutrrrServer::actingAs($user)->tool(ListRepliesTool::class, ['reply_id' => $foreign->id])->assertHasErrors();
    ShoutrrrServer::actingAs($user)->tool(ManageReplyTool::class, ['reply_id' => $foreign->id, 'action' => 'archive'])->assertHasErrors();

    expect($foreign->newQueryWithoutScopes()->find($foreign->id)->status)->not->toBe(ReplyStatus::Archived);
});

test('inbox tools are hidden when the instance turns the feature off', function (): void {
    [$user] = inboxUser();
    config()->set(['engagement.enabled' => false, 'messages.enabled' => false]);

    ShoutrrrServer::actingAs($user)->tools()
        ->assertNotRegistered([ListRepliesTool::class, ManageReplyTool::class, ListConversationsTool::class, ManageConversationTool::class]);
});

test('conversation tools list, read, mark read and send a DM only with confirm', function (): void {
    [$user, $workspace] = inboxUser();
    $conversation = Conversation::factory()->for(inboxAccount($workspace), 'account')->create([
        'workspace_id' => $workspace->id, 'platform' => Platform::X, 'unread_count' => 2, 'counterpart_handle' => 'sam',
    ]);
    $connector = Mockery::mock(DirectMessageConnector::class);
    $connector->shouldReceive('sendMessage')->once()->andReturn(MessageSendResult::ok('dm-1'));
    $registry = Mockery::mock(MessageConnectorRegistry::class);
    $registry->shouldReceive('for')->andReturn($connector);
    app()->instance(MessageConnectorRegistry::class, $registry);

    ShoutrrrServer::actingAs($user)->tool(ListConversationsTool::class, [])->assertOk()->assertSee('sam');
    ShoutrrrServer::actingAs($user)->tool(ListConversationsTool::class, ['conversation_id' => $conversation->id])->assertOk();
    ShoutrrrServer::actingAs($user)->tool(ManageConversationTool::class, ['conversation_id' => $conversation->id, 'action' => 'mark_read'])->assertOk();
    expect($conversation->fresh()->unread_count)->toBe(0);

    ShoutrrrServer::actingAs($user)->tool(ManageConversationTool::class, ['conversation_id' => $conversation->id, 'action' => 'reply', 'text' => 'hi'])
        ->assertHasErrors();
    ShoutrrrServer::actingAs($user)->tool(ManageConversationTool::class, ['conversation_id' => $conversation->id, 'action' => 'reply', 'text' => 'hi', 'confirm' => true])
        ->assertOk();

    expect(DirectMessage::query()->where('conversation_id', $conversation->id)->where('is_ours', true)->count())->toBe(1);
});

test('conversation tools cannot reach another workspace', function (): void {
    [$user] = inboxUser();
    $other = Workspace::factory()->create();
    $foreign = Conversation::factory()->for(inboxAccount($other), 'account')->create(['workspace_id' => $other->id]);

    ShoutrrrServer::actingAs($user)->tool(ListConversationsTool::class, ['conversation_id' => $foreign->id])->assertHasErrors();
    ShoutrrrServer::actingAs($user)->tool(ManageConversationTool::class, ['conversation_id' => $foreign->id, 'action' => 'archive'])->assertHasErrors();

    expect($foreign->newQueryWithoutScopes()->find($foreign->id)->archived_at)->toBeNull();
});
