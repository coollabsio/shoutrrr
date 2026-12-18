<?php

declare(strict_types=1);

use App\Dto\Messaging\MessageSendResult;
use App\Enums\EngagementStatus;
use App\Enums\Platform;
use App\Enums\WorkspaceRole;
use App\Exceptions\TokenRefreshException;
use App\Models\ConnectedAccount;
use App\Models\ConnectedAccountSecret;
use App\Models\Conversation;
use App\Models\DirectMessage;
use App\Models\PostMedia;
use App\Models\PostTargetReply;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMembership;
use App\Services\Messaging\Contracts\DirectMessageConnector;
use App\Services\Messaging\MessageActions;
use App\Services\Messaging\MessageConnectorRegistry;
use App\Services\Publishing\TokenManager;
use Illuminate\Support\Facades\Context;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    config()->set('messages.enabled', true);

    $this->workspace = Workspace::factory()->create();
    $this->user = User::factory()->create(['current_workspace_id' => $this->workspace->id]);
    WorkspaceMembership::factory()->create([
        'workspace_id' => $this->workspace->id, 'user_id' => $this->user->id, 'role' => WorkspaceRole::Owner,
    ]);
    Context::add('workspace_id', $this->workspace->id);

    $this->account = ConnectedAccount::factory()->create([
        'workspace_id' => $this->workspace->id,
        'platform' => Platform::X,
        'capabilities' => ['dm_enabled' => true],
        'token_expires_at' => now()->addHour(),
    ]);
    ConnectedAccountSecret::factory()->create(['connected_account_id' => $this->account->id, 'access_token' => 'tok']);
    $this->conversation = Conversation::factory()->for($this->account, 'account')->create([
        'workspace_id' => $this->workspace->id,
        'platform' => Platform::X,
    ]);
});

function messageActionsWithConnector(?MessageSendResult $result, int $calls = 1): MessageActions
{
    $connector = Mockery::mock(DirectMessageConnector::class);
    $expectation = $connector->shouldReceive('sendMessage');
    $result === null ? $expectation->never() : $expectation->times($calls)->andReturn($result);

    $registry = Mockery::mock(MessageConnectorRegistry::class);
    $registry->shouldReceive('for')->andReturn($connector);

    return new MessageActions($registry, app(TokenManager::class));
}

test('send records an outbound message and claims media', function (): void {
    $media = PostMedia::factory()->create(['workspace_id' => test()->workspace->id]);

    $result = messageActionsWithConnector(MessageSendResult::ok('remote-1'))
        ->send(test()->conversation, 'hello', [$media->id]);

    expect($result->isOk())->toBeTrue()
        ->and($result->row)->toBeInstanceOf(DirectMessage::class)
        ->and($result->row->text)->toBe('hello')
        ->and($result->row->our_remote_id)->toBe('remote-1')
        ->and($media->refresh()->direct_message_id)->toBe($result->row->id);
});

test('send refuses a disabled account and never calls the connector', function (): void {
    test()->account->forceFill(['disabled_at' => now()])->save();

    $result = messageActionsWithConnector(null)->send(test()->conversation->fresh(), 'hello', []);

    expect($result->status)->toBe(EngagementStatus::Unsupported)
        ->and($result->possiblySent)->toBeFalse()
        ->and(DirectMessage::withoutGlobalScopes()->count())->toBe(0);
});

test('expired login returns 403 on the web reply', function (): void {
    $this->mock(TokenManager::class)->shouldReceive('fresh')->andThrow(new TokenRefreshException('expired'));

    $this->actingAs($this->user)
        ->postJson('/messages/'.$this->conversation->id.'/reply', ['text' => 'hello'])
        ->assertForbidden()
        ->assertJsonPath('status', 'auth_expired');
});

test('closed window reports windowClosed', function (): void {
    test()->conversation->forceFill(['messaging_window_expires_at' => now()->subMinute()])->save();

    $result = messageActionsWithConnector(null)->send(test()->conversation->fresh(), 'late', []);

    expect($result->windowClosed)->toBeTrue()
        ->and($result->status)->toBe(EngagementStatus::Unsupported)
        ->and($result->message)->toBe('The 24-hour reply window has closed.');
});

test('platform failure after the request reports possiblySent, and retryAfter passes through', function (): void {
    $failed = messageActionsWithConnector(MessageSendResult::failed('boom'))->send(test()->conversation, 'hi', []);
    $limited = messageActionsWithConnector(MessageSendResult::rateLimited('slow', 42))->send(test()->conversation, 'hi', []);

    expect($failed->status)->toBe(EngagementStatus::Failed)
        ->and($failed->possiblySent)->toBeTrue()
        ->and($limited->status)->toBe(EngagementStatus::RateLimited)
        ->and($limited->retryAfter)->toBe(42)
        ->and($limited->possiblySent)->toBeFalse();
});

test('find is scoped to the workspace and fails closed without one', function (): void {
    $actions = app(MessageActions::class);
    $foreign = Conversation::factory()->create(['workspace_id' => Workspace::factory()->create()->id]);

    expect($actions->find(test()->conversation->id)?->id)->toBe(test()->conversation->id)
        ->and($actions->find($foreign->id))->toBeNull()
        ->and($actions->find('not-a-uuid'))->toBeNull();

    Context::forget('workspace_id');
    expect($actions->find(test()->conversation->id))->toBeNull();
});

test('messages pages newest first by keyset', function (): void {
    foreach ([1, 2, 3] as $i) {
        DirectMessage::factory()->for(test()->conversation)->create([
            'workspace_id' => test()->workspace->id,
            'text' => "m{$i}",
            'remote_created_at' => now()->subMinutes(10 - $i),
        ]);
    }
    $actions = app(MessageActions::class);

    $first = $actions->messages(test()->conversation, null, 2);
    expect($first->items())->toHaveCount(2)
        ->and($first->items()[0]->text)->toBe('m3')
        ->and($first->hasMorePages())->toBeTrue();

    $second = $actions->messages(test()->conversation, $first->nextCursor()?->encode(), 2);
    expect($second->items())->toHaveCount(1)->and($second->items()[0]->text)->toBe('m1');
});

test('send rejects media already linked to a comment reply', function (): void {
    $reply = PostTargetReply::factory()->create(['workspace_id' => test()->workspace->id]);
    $media = PostMedia::factory()->create(['workspace_id' => test()->workspace->id, 'post_target_reply_id' => $reply->id]);

    expect(fn () => messageActionsWithConnector(null)->send(test()->conversation, 'x', [$media->id]))
        ->toThrow(ValidationException::class);
});
