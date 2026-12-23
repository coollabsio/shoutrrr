<?php

use App\Dto\Messaging\MessageSendResult;
use App\Enums\McpAccess;
use App\Enums\Platform;
use App\Mcp\Servers\ShoutrrrServer;
use App\Mcp\Tools\ArchiveConversationTool;
use App\Mcp\Tools\GetConversationTool;
use App\Mcp\Tools\ListConversationsTool;
use App\Mcp\Tools\MarkConversationReadTool;
use App\Mcp\Tools\SendDirectMessageTool;
use App\Models\ConnectedAccount;
use App\Models\ConnectedAccountSecret;
use App\Models\Conversation;
use App\Models\DirectMessage;
use App\Models\PostMedia;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Messaging\Contracts\DirectMessageConnector;
use App\Services\Messaging\MessageConnectorRegistry;
use App\Support\InstanceSettings;
use Illuminate\Support\Facades\Exceptions;
use Mockery\MockInterface;

/**
 * @return array{0: User, 1: Workspace, 2: Conversation, 3: ConnectedAccount}
 */
function conversationToolsActor(McpAccess $access = McpAccess::Full, Platform $platform = Platform::X): array
{
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $user->forceFill(['current_workspace_id' => $workspace->id])->save();
    bindTokenToWorkspace($user, $workspace, $access);

    $account = ConnectedAccount::factory()->create([
        'workspace_id' => $workspace->id,
        'platform' => $platform,
        'handle' => '@brand',
        'token_expires_at' => now()->addHour(),
    ]);
    ConnectedAccountSecret::factory()->create(['connected_account_id' => $account->id, 'access_token' => 'tok']);
    $conversation = Conversation::factory()->for($account, 'account')->create([
        'workspace_id' => $workspace->id,
        'platform' => $platform,
        'counterpart_handle' => '@friend',
        'unread_count' => 2,
        'last_message_at' => now()->subMinute(),
    ]);
    DirectMessage::factory()->create([
        'workspace_id' => $workspace->id,
        'conversation_id' => $conversation->id,
        'remote_created_at' => now()->subMinute(),
        'text' => 'hello brand',
    ]);

    return [$user, $workspace, $conversation, $account];
}

function conversationToolsConnector(): MockInterface
{
    $connector = Mockery::mock(DirectMessageConnector::class);
    $registry = Mockery::mock(MessageConnectorRegistry::class);
    $registry->shouldReceive('for')->andReturn($connector);
    app()->instance(MessageConnectorRegistry::class, $registry);

    return $connector;
}

test('send_direct_message requires confirm and never calls the connector', function (): void {
    [$user, $workspace, $conversation] = conversationToolsActor();
    conversationToolsConnector()->shouldNotReceive('sendMessage');
    $media = PostMedia::factory()->create(['workspace_id' => $workspace->id]);

    ShoutrrrServer::actingAs($user)->tool(SendDirectMessageTool::class, ['conversation_id' => $conversation->id, 'text' => 'thanks', 'media_ids' => [$media->id]])
        ->assertHasErrors(['This will send a direct message as @brand on X to @friend: "thanks" with 1 media.']);

    expect(DirectMessage::query()->where('is_ours', true)->count())->toBe(0)
        ->and($media->fresh()->direct_message_id)->toBeNull();
});

test('send_direct_message reports a closed window before asking to confirm', function (): void {
    [$user, , $conversation] = conversationToolsActor(platform: Platform::Instagram);
    $conversation->forceFill(['messaging_window_expires_at' => now()->subMinute()])->save();
    conversationToolsConnector()->shouldNotReceive('sendMessage');

    ShoutrrrServer::actingAs($user)->tool(SendDirectMessageTool::class, ['conversation_id' => $conversation->id, 'text' => 'hi'])
        ->assertHasErrors(['The 24-hour reply window has closed.'])
        ->assertDontSee('This will send a direct message');
});

test('send_direct_message reports a disabled account before asking to confirm', function (): void {
    [$user, , $conversation, $account] = conversationToolsActor();
    $account->forceFill(['disabled_at' => now()])->save();
    conversationToolsConnector()->shouldNotReceive('sendMessage');

    ShoutrrrServer::actingAs($user)->tool(SendDirectMessageTool::class, ['conversation_id' => $conversation->id, 'text' => 'hi'])
        ->assertHasErrors(['This account is disabled in the workspace. Enable it to reply.'])
        ->assertDontSee('This will send a direct message');
});

test('an unconfirmed send does not burn the idempotency_key', function (): void {
    [$user, , $conversation] = conversationToolsActor();
    conversationToolsConnector()->shouldReceive('sendMessage')->once()->andReturn(MessageSendResult::ok('dm-1'));
    $args = ['conversation_id' => $conversation->id, 'text' => 'thanks', 'idempotency_key' => 'dm-k1'];

    ShoutrrrServer::actingAs($user)->tool(SendDirectMessageTool::class, $args)->assertHasErrors();
    $sent = structuredContentOf(ShoutrrrServer::actingAs($user)->tool(SendDirectMessageTool::class, [...$args, 'confirm' => true])->assertOk());

    expect($sent['status'])->toBe('sent')
        ->and($sent['message']['text'])->toBe('thanks')
        ->and($sent['message']['is_ours'])->toBeTrue();
    expectMatchesSchema(app(SendDirectMessageTool::class)->toArray()['outputSchema'], $sent);

    // A replay returns the stored result instead of sending again.
    ShoutrrrServer::actingAs($user)->tool(SendDirectMessageTool::class, [...$args, 'confirm' => true])->assertOk();
});

test('send_direct_message rejects Bluesky media before any send', function (): void {
    [$user, $workspace, $conversation] = conversationToolsActor(platform: Platform::Bluesky);
    conversationToolsConnector()->shouldNotReceive('sendMessage');
    $media = PostMedia::factory()->create(['workspace_id' => $workspace->id]);

    ShoutrrrServer::actingAs($user)->tool(SendDirectMessageTool::class, ['conversation_id' => $conversation->id, 'text' => 'x', 'media_ids' => [$media->id], 'confirm' => true])
        ->assertHasErrors();

    expect($media->fresh()->direct_message_id)->toBeNull();
});

test('a closed window is an error and releases the key', function (): void {
    [$user, , $conversation] = conversationToolsActor(platform: Platform::Instagram);
    $conversation->forceFill(['messaging_window_expires_at' => now()->subMinute()])->save();
    conversationToolsConnector()->shouldNotReceive('sendMessage');
    $args = ['conversation_id' => $conversation->id, 'text' => 'hi', 'confirm' => true, 'idempotency_key' => 'dm-k2'];

    ShoutrrrServer::actingAs($user)->tool(SendDirectMessageTool::class, $args)->assertHasErrors(['The 24-hour reply window has closed.']);
    ShoutrrrServer::actingAs($user)->tool(SendDirectMessageTool::class, $args)->assertHasErrors(['The 24-hour reply window has closed.']);
});

test('a possibly-sent failure is replayed as the same error', function (): void {
    [$user, , $conversation] = conversationToolsActor();
    conversationToolsConnector()->shouldReceive('sendMessage')->once()->andReturn(MessageSendResult::failed('timeout'));
    $args = ['conversation_id' => $conversation->id, 'text' => 'hi', 'confirm' => true, 'idempotency_key' => 'dm-k3'];

    ShoutrrrServer::actingAs($user)->tool(SendDirectMessageTool::class, $args)->assertHasErrors(['It may have gone through anyway']);
    ShoutrrrServer::actingAs($user)->tool(SendDirectMessageTool::class, $args)->assertHasErrors(['It may have gone through anyway']);
});

test('a message the platform accepted but we could not save is replayed as an error, not re-sent', function (): void {
    Exceptions::fake();
    [$user, , $conversation] = conversationToolsActor();
    conversationToolsConnector()->shouldReceive('sendMessage')->once()->andReturn(MessageSendResult::ok('dm-1'));
    DirectMessage::creating(fn (): never => throw new RuntimeException('database blip'));
    $args = ['conversation_id' => $conversation->id, 'text' => 'hi', 'confirm' => true, 'idempotency_key' => 'dm-saved'];

    ShoutrrrServer::actingAs($user)->tool(SendDirectMessageTool::class, $args)->assertHasErrors(['It may have gone through anyway']);
    ShoutrrrServer::actingAs($user)->tool(SendDirectMessageTool::class, $args)->assertHasErrors(['It may have gone through anyway']);

    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'database blip');
});

test('a delivered attachment we could not save is replayed as an error, not re-sent', function (): void {
    Exceptions::fake();
    [$user, $workspace, $conversation] = conversationToolsActor();
    $media = PostMedia::factory()->create(['workspace_id' => $workspace->id]);
    conversationToolsConnector()->shouldReceive('sendMessage')->once()
        ->andReturn(MessageSendResult::rateLimited('slow down', 60)->withRemoteMessageId('dm-attachment'));
    DirectMessage::creating(fn (): never => throw new RuntimeException('database blip'));
    $args = ['conversation_id' => $conversation->id, 'text' => 'hi', 'media_ids' => [$media->id], 'confirm' => true, 'idempotency_key' => 'dm-partial'];

    ShoutrrrServer::actingAs($user)->tool(SendDirectMessageTool::class, $args)->assertHasErrors(['It may have gone through anyway']);
    ShoutrrrServer::actingAs($user)->tool(SendDirectMessageTool::class, $args)->assertHasErrors(['It may have gone through anyway']);

    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'database blip');
});

test('a rate limit releases the key and reports when to retry', function (): void {
    [$user, , $conversation] = conversationToolsActor();
    conversationToolsConnector()->shouldReceive('sendMessage')->twice()
        ->andReturn(MessageSendResult::rateLimited('slow down', 60), MessageSendResult::ok('dm-2'));
    $args = ['conversation_id' => $conversation->id, 'text' => 'hi', 'confirm' => true, 'idempotency_key' => 'dm-k4'];

    ShoutrrrServer::actingAs($user)->tool(SendDirectMessageTool::class, $args)->assertHasErrors(['slow down', 'Retry after 60 seconds.']);
    ShoutrrrServer::actingAs($user)->tool(SendDirectMessageTool::class, $args)->assertOk();
});

test('list and get conversation return schema-conformant output and reading marks nothing read', function (): void {
    [$user, , $conversation] = conversationToolsActor(McpAccess::ReadOnly);

    $list = structuredContentOf(ShoutrrrServer::actingAs($user)->tool(ListConversationsTool::class, [])->assertOk());
    expectMatchesSchema(app(ListConversationsTool::class)->toArray()['outputSchema'], $list);
    expect($list['data'])->toHaveCount(1)
        ->and($list['data'][0]['id'])->toBe($conversation->id)
        ->and($list['has_more'])->toBeFalse();

    $thread = structuredContentOf(ShoutrrrServer::actingAs($user)->tool(GetConversationTool::class, ['conversation_id' => $conversation->id])->assertOk());
    expectMatchesSchema(app(GetConversationTool::class)->toArray()['outputSchema'], $thread);
    expect($thread['conversation']['id'])->toBe($conversation->id)
        ->and($thread['messages'])->toHaveCount(1)
        ->and($thread['messages'][0]['text'])->toBe('hello brand')
        ->and($conversation->fresh()->unread_count)->toBe(2);
});

test('get_conversation errors for an unknown or foreign conversation', function (): void {
    [$user] = conversationToolsActor();
    [, , $foreign] = conversationToolsActor();

    ShoutrrrServer::actingAs($user)->tool(GetConversationTool::class, ['conversation_id' => fake()->uuid()])->assertHasErrors();
    ShoutrrrServer::actingAs($user)->tool(GetConversationTool::class, ['conversation_id' => $foreign->id])->assertHasErrors();
    ShoutrrrServer::actingAs($user)->tool(MarkConversationReadTool::class, ['conversation_id' => $foreign->id])->assertHasErrors();

    expect($foreign->fresh()->unread_count)->toBe(2);
});

test('mark read and archive act on the conversation', function (): void {
    [$user, , $conversation] = conversationToolsActor();

    $read = structuredContentOf(ShoutrrrServer::actingAs($user)->tool(MarkConversationReadTool::class, ['conversation_id' => $conversation->id])->assertOk());
    expectMatchesSchema(app(MarkConversationReadTool::class)->toArray()['outputSchema'], $read);
    expect($conversation->fresh()->unread_count)->toBe(0);

    $archived = structuredContentOf(ShoutrrrServer::actingAs($user)->tool(ArchiveConversationTool::class, ['conversation_id' => $conversation->id])->assertOk());
    expectMatchesSchema(app(ArchiveConversationTool::class)->toArray()['outputSchema'], $archived);
    expect($conversation->fresh()->archived_at)->not->toBeNull();
});

test('write DM tools hidden on read-only', function (): void {
    [$user] = conversationToolsActor(McpAccess::ReadOnly);

    ShoutrrrServer::actingAs($user)->tools()
        ->assertRegistered([ListConversationsTool::class, GetConversationTool::class])
        ->assertNotRegistered([SendDirectMessageTool::class, MarkConversationReadTool::class, ArchiveConversationTool::class]);
});

test('write DM tools refuse on read-only connections even when called directly', function (): void {
    [$user, , $conversation] = conversationToolsActor(McpAccess::ReadOnly);
    conversationToolsConnector()->shouldNotReceive('sendMessage');

    ShoutrrrServer::actingAs($user)->tool(SendDirectMessageTool::class, ['conversation_id' => $conversation->id, 'text' => 'hi', 'confirm' => true])
        ->assertHasErrors();
});

test('DM tools are hidden when messages are disabled', function (): void {
    [$user] = conversationToolsActor();
    $tools = [ListConversationsTool::class, GetConversationTool::class, SendDirectMessageTool::class, MarkConversationReadTool::class, ArchiveConversationTool::class];

    ShoutrrrServer::actingAs($user)->tools()->assertRegistered($tools);

    app(InstanceSettings::class)->update(['messages_enabled' => false]);

    ShoutrrrServer::actingAs($user)->tools()->assertNotRegistered($tools);
});

test('list_conversations rejects get_conversation cursor as a tool error', function (): void {
    [$user, $workspace, $conversation] = conversationToolsActor(McpAccess::ReadOnly);
    DirectMessage::factory()->create([
        'workspace_id' => $workspace->id,
        'conversation_id' => $conversation->id,
        'remote_created_at' => now()->subHours(2),
    ]);

    $thread = structuredContentOf(ShoutrrrServer::actingAs($user)->tool(GetConversationTool::class, ['conversation_id' => $conversation->id, 'limit' => 1])->assertOk());

    expect($thread['next_cursor'])->toBeString();

    ShoutrrrServer::actingAs($user)->tool(ListConversationsTool::class, ['cursor' => $thread['next_cursor']])
        ->assertHasErrors(['This cursor was not issued by this list.']);
    ShoutrrrServer::actingAs($user)->tool(GetConversationTool::class, ['conversation_id' => $conversation->id, 'cursor' => 'not-a-cursor'])
        ->assertHasErrors(['This cursor was not issued by this list.']);
});

test('list_conversations takes archived as a JSON boolean', function (): void {
    [$user, , $conversation] = conversationToolsActor();
    $conversation->forceFill(['archived_at' => now()])->save();

    $archived = structuredContentOf(ShoutrrrServer::actingAs($user)->tool(ListConversationsTool::class, ['archived' => true])->assertOk());
    $open = structuredContentOf(ShoutrrrServer::actingAs($user)->tool(ListConversationsTool::class, ['archived' => false])->assertOk());

    expect(array_column($archived['data'], 'id'))->toBe([$conversation->id])
        ->and($open['data'])->toBe([]);
});
