<?php

use App\Dto\Messaging\MessageSendResult;
use App\Enums\MessageDirection;
use App\Enums\Platform;
use App\Models\ConnectedAccount;
use App\Models\ConnectedAccountSecret;
use App\Models\Conversation;
use App\Models\DirectMessage;
use App\Models\IdempotencyKey;
use App\Models\PostMedia;
use App\Models\Workspace;
use App\Services\Messaging\Contracts\DirectMessageConnector;
use App\Services\Messaging\MessageConnectorRegistry;
use App\Support\InstanceSettings;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\Exceptions;
use Mockery\MockInterface;

/**
 * A connected account on `$platform` with one conversation.
 *
 * @param  array<string, mixed>  $overrides
 * @return array{account: ConnectedAccount, conversation: Conversation}
 */
function conversationsApiSeed(Workspace $workspace, Platform $platform = Platform::X, array $overrides = []): array
{
    $account = ConnectedAccount::factory()->create([
        'workspace_id' => $workspace->id,
        'platform' => $platform,
        'token_expires_at' => now()->addHour(),
    ]);
    ConnectedAccountSecret::factory()->create(['connected_account_id' => $account->id, 'access_token' => 'tok']);

    $conversation = Conversation::factory()->for($account, 'account')->create([
        'workspace_id' => $workspace->id,
        'platform' => $platform,
        'last_message_at' => now()->subHour(),
        ...$overrides,
    ]);

    return ['account' => $account, 'conversation' => $conversation];
}

/**
 * Bind a mocked DM connector and return it for expectations.
 */
function conversationsApiConnector(): MockInterface
{
    $connector = Mockery::mock(DirectMessageConnector::class);
    $registry = Mockery::mock(MessageConnectorRegistry::class);
    $registry->shouldReceive('for')->andReturn($connector);
    app()->instance(MessageConnectorRegistry::class, $registry);

    return $connector;
}

test('lists conversations newest first with cursor', function (): void {
    [, $workspace, $token] = issuedKey('read');
    $oldest = conversationsApiSeed($workspace, overrides: ['last_message_at' => now()->subDays(3)]);
    $newest = conversationsApiSeed($workspace, overrides: [
        'last_message_at' => now()->subMinute(),
        'unread_count' => 2,
        'last_message_preview' => 'hey there',
        'counterpart_avatar_url' => 'https://example.test/a.png',
    ]);
    $middle = conversationsApiSeed($workspace, overrides: ['last_message_at' => now()->subDay()]);
    conversationsApiSeed($workspace, overrides: ['archived_at' => now()]);

    $first = $this->withToken($token)->getJson('/api/v1/conversations?limit=2')->assertOk();

    expect(array_column($first->json('data'), 'id'))->toBe([$newest['conversation']->id, $middle['conversation']->id])
        ->and($first->json('has_more'))->toBeTrue()
        ->and($first->json('next_cursor'))->toBeString()
        ->and($first->json('data.0'))->toBe([
            'id' => $newest['conversation']->id,
            'connected_account_id' => $newest['account']->id,
            'platform' => 'x',
            'counterpart' => [
                'handle' => $newest['conversation']->counterpart_handle,
                'name' => $newest['conversation']->counterpart_name,
                'avatar_url' => 'https://example.test/a.png',
            ],
            'last_message_at' => $newest['conversation']->last_message_at->toIso8601String(),
            'last_message_preview' => 'hey there',
            'unread_count' => 2,
            'read' => false,
            'archived' => false,
            'can_reply_now' => true,
            'reply_window_expires_at' => null,
            'capabilities' => ['media' => true],
        ]);

    $second = $this->withToken($token)->getJson('/api/v1/conversations?limit=2&cursor='.$first->json('next_cursor'))->assertOk();

    expect(array_column($second->json('data'), 'id'))->toBe([$oldest['conversation']->id])
        ->and($second->json('has_more'))->toBeFalse()
        ->and($second->json('next_cursor'))->toBeNull();

    $this->withToken($token)->getJson('/api/v1/conversations?archived=1')
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.archived', true);
    $this->withToken($token)->getJson("/api/v1/conversations?account_id={$middle['account']->id}")
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $middle['conversation']->id);
    $this->withToken($token)->getJson('/api/v1/conversations?platform=bluesky')
        ->assertOk()->assertJsonCount(0, 'data');
    $this->withToken($token)->getJson('/api/v1/conversations?limit=101')->assertUnprocessable()->assertJsonValidationErrors('limit');
    $this->withToken($token)->getJson('/api/v1/conversations?platform=bogus')->assertUnprocessable()->assertJsonValidationErrors('platform');
});

test('archived accepts true and false as words as well as 1 and 0', function (): void {
    [, $workspace, $token] = issuedKey('read');
    $open = conversationsApiSeed($workspace);
    $archived = conversationsApiSeed($workspace, overrides: ['archived_at' => now()]);

    foreach (['true', '1'] as $value) {
        $this->withToken($token)->getJson("/api/v1/conversations?archived={$value}")
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $archived['conversation']->id);
    }

    foreach (['false', '0'] as $value) {
        $this->withToken($token)->getJson("/api/v1/conversations?archived={$value}")
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $open['conversation']->id);
    }

    $this->withToken($token)->getJson('/api/v1/conversations?archived=maybe')
        ->assertUnprocessable()->assertJsonValidationErrors('archived');

    $parameters = collect($this->getJson('/api/v1/openapi.json')->json('paths./conversations.get.parameters'));
    expect($parameters->firstWhere('name', 'archived')['schema']['type'])->toBe('boolean');
});

test('conversation list never includes another workspace conversations', function (): void {
    [, $workspace, $token] = issuedKey('read');
    $mine = conversationsApiSeed($workspace);
    conversationsApiSeed(Workspace::factory()->create(), overrides: ['last_message_at' => now()]);

    $this->withToken($token)->getJson('/api/v1/conversations')
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $mine['conversation']->id);
});

test('capabilities and window reflect the platform and the account', function (): void {
    [, $workspace, $token] = issuedKey('read');
    $closed = conversationsApiSeed($workspace, Platform::Instagram, ['messaging_window_expires_at' => now()->subMinute(), 'last_message_at' => now()]);
    $bluesky = conversationsApiSeed($workspace, Platform::Bluesky, ['last_message_at' => now()->subMinute()]);

    $response = $this->withToken($token)->getJson('/api/v1/conversations')->assertOk();

    expect($response->json('data.0.id'))->toBe($closed['conversation']->id)
        ->and($response->json('data.0.can_reply_now'))->toBeFalse()
        ->and($response->json('data.0.reply_window_expires_at'))->toBe($closed['conversation']->messaging_window_expires_at->toIso8601String())
        ->and($response->json('data.1.id'))->toBe($bluesky['conversation']->id)
        ->and($response->json('data.1.can_reply_now'))->toBeTrue()
        ->and($response->json('data.1.capabilities'))->toBe(['media' => false]);
});

test('messages page walks back in time', function (): void {
    [, $workspace, $token] = issuedKey('read');
    $seed = conversationsApiSeed($workspace, overrides: ['unread_count' => 3]);
    $messages = collect(range(1, 5))->map(fn (int $i): DirectMessage => DirectMessage::factory()->create([
        'workspace_id' => $workspace->id,
        'conversation_id' => $seed['conversation']->id,
        'remote_created_at' => now()->subMinutes(10 - $i),
        'text' => "message {$i}",
    ]));
    $ours = DirectMessage::factory()->create([
        'workspace_id' => $workspace->id,
        'conversation_id' => $seed['conversation']->id,
        'remote_created_at' => now(),
        'direction' => MessageDirection::Outbound,
        'is_ours' => true,
        'text' => 'mine',
    ]);
    $media = PostMedia::factory()->create(['workspace_id' => $workspace->id, 'direct_message_id' => $ours->id, 'alt_text' => 'a cat']);
    $url = "/api/v1/conversations/{$seed['conversation']->id}/messages";

    $first = $this->withToken($token)->getJson($url.'?limit=4')->assertOk();

    expect(array_column($first->json('data'), 'text'))->toBe(['message 3', 'message 4', 'message 5', 'mine'])
        ->and($first->json('has_more'))->toBeTrue()
        ->and($first->json('data.3'))->toBe([
            'id' => $ours->id,
            'direction' => 'outbound',
            'text' => 'mine',
            'attachments' => [['kind' => $media->kind, 'url' => $media->url(), 'mime' => $media->mime, 'alt_text' => 'a cat']],
            'created_at' => $ours->remote_created_at->toIso8601String(),
            'is_ours' => true,
            'send_status' => null,
        ]);

    $second = $this->withToken($token)->getJson($url.'?limit=4&cursor='.$first->json('next_cursor'))->assertOk();

    expect(array_column($second->json('data'), 'id'))->toBe([$messages[0]->id, $messages[1]->id])
        ->and($second->json('has_more'))->toBeFalse()
        ->and($second->json('next_cursor'))->toBeNull()
        ->and($seed['conversation']->fresh()->unread_count)->toBe(3);
});

test('send with media claims it', function (): void {
    [, $workspace, $token] = issuedKey('write');
    $seed = conversationsApiSeed($workspace);
    $media = PostMedia::factory()->create(['workspace_id' => $workspace->id]);
    conversationsApiConnector()->shouldReceive('sendMessage')->once()
        ->withArgs(fn ($account, $conversation, string $text, array $credentials, array $sent): bool => $text === 'look' && $sent[0]->id === $media->id)
        ->andReturn(MessageSendResult::ok('dm-1'));

    $response = $this->withToken($token)->withHeader('Idempotency-Key', 'send-1')
        ->postJson("/api/v1/conversations/{$seed['conversation']->id}/messages", ['text' => 'look', 'media_ids' => [$media->id]])
        ->assertCreated();

    expect($response->json('message.text'))->toBe('look')
        ->and($response->json('message.is_ours'))->toBeTrue()
        ->and($response->json('message.direction'))->toBe('outbound')
        ->and($response->json('message.send_status'))->toBe('sent')
        ->and($response->json('message.attachments.0.url'))->toBe($media->url())
        ->and($media->fresh()->direct_message_id)->toBe($response->json('message.id'));

    $this->withToken($token)->withHeader('Idempotency-Key', 'send-1')
        ->postJson("/api/v1/conversations/{$seed['conversation']->id}/messages", ['text' => 'look', 'media_ids' => [$media->id]])
        ->assertCreated()->assertHeader('Idempotent-Replayed', 'true');
});

test('a message the platform accepted but we could not save is stored and replayed, not re-sent', function (): void {
    Exceptions::fake();
    [, $workspace, $token] = issuedKey('write');
    $seed = conversationsApiSeed($workspace);
    conversationsApiConnector()->shouldReceive('sendMessage')->once()->andReturn(MessageSendResult::ok('dm-1'));
    DirectMessage::creating(fn (): never => throw new RuntimeException('database blip'));
    $url = "/api/v1/conversations/{$seed['conversation']->id}/messages";

    $first = $this->withToken($token)->withHeader('Idempotency-Key', 'saved-1')->postJson($url, ['text' => 'hi'])
        ->assertStatus(502)->assertJsonPath('status', 'failed');

    expect($first->json('message'))->toContain('check the conversation');

    $this->withToken($token)->withHeader('Idempotency-Key', 'saved-1')->postJson($url, ['text' => 'hi'])
        ->assertStatus(502)->assertHeader('Idempotent-Replayed', 'true');

    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'database blip');
});

test('a message whose attachment landed before a definite failure is stored and replayed, not re-sent', function (MessageSendResult $failure, int $status): void {
    [, $workspace, $token] = issuedKey('write');
    $seed = conversationsApiSeed($workspace);
    $media = PostMedia::factory()->create(['workspace_id' => $workspace->id]);
    conversationsApiConnector()->shouldReceive('sendMessage')->once()->andReturn($failure->withRemoteMessageId('dm-attachment'));
    $url = "/api/v1/conversations/{$seed['conversation']->id}/messages";
    $body = ['text' => 'hi', 'media_ids' => [$media->id]];

    $first = $this->withToken($token)->withHeader('Idempotency-Key', 'partial-1')->postJson($url, $body)->assertStatus($status);

    expect($first->json('message'))->toContain('check the conversation')
        ->and($media->refresh()->direct_message_id)->not->toBeNull();

    $this->withToken($token)->withHeader('Idempotency-Key', 'partial-1')->postJson($url, $body)
        ->assertStatus($status)->assertHeader('Idempotent-Replayed', 'true');
})->with([
    'rate limited' => fn (): array => [MessageSendResult::rateLimited('slow down', 60), 429],
    'login expired' => fn (): array => [MessageSendResult::authExpired('expired'), 403],
]);

test('a delivered attachment we could not save is stored and replayed, not re-sent', function (): void {
    Exceptions::fake();
    [, $workspace, $token] = issuedKey('write');
    $seed = conversationsApiSeed($workspace);
    $media = PostMedia::factory()->create(['workspace_id' => $workspace->id]);
    conversationsApiConnector()->shouldReceive('sendMessage')->once()
        ->andReturn(MessageSendResult::rateLimited('slow down', 60)->withRemoteMessageId('dm-attachment'));
    DirectMessage::creating(fn (): never => throw new RuntimeException('database blip'));
    $url = "/api/v1/conversations/{$seed['conversation']->id}/messages";
    $body = ['text' => 'hi', 'media_ids' => [$media->id]];

    $this->withToken($token)->withHeader('Idempotency-Key', 'partial-2')->postJson($url, $body)->assertStatus(429);
    $this->withToken($token)->withHeader('Idempotency-Key', 'partial-2')->postJson($url, $body)
        ->assertStatus(429)->assertHeader('Idempotent-Replayed', 'true');

    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'database blip');
});

test('send rejects media from another workspace or already attached with 422', function (): void {
    [, $workspace, $token] = issuedKey('write');
    $seed = conversationsApiSeed($workspace);
    $foreign = PostMedia::factory()->create();
    $attached = PostMedia::factory()->create(['workspace_id' => $workspace->id, 'direct_message_id' => DirectMessage::factory()->create(['workspace_id' => $workspace->id, 'conversation_id' => $seed['conversation']->id])->id]);
    conversationsApiConnector()->shouldReceive('sendMessage')->never();
    $url = "/api/v1/conversations/{$seed['conversation']->id}/messages";

    $this->withToken($token)->withHeader('Idempotency-Key', 'm-1')->postJson($url, ['text' => 'x', 'media_ids' => [$foreign->id]])
        ->assertUnprocessable()->assertJsonValidationErrors('media_ids.0');
    $this->withToken($token)->withHeader('Idempotency-Key', 'm-2')->postJson($url, ['text' => 'x', 'media_ids' => [$attached->id]])
        ->assertUnprocessable()->assertJsonValidationErrors('media_ids.0');
    $this->withToken($token)->withHeader('Idempotency-Key', 'm-3')->postJson($url, [])
        ->assertUnprocessable()->assertJsonValidationErrors('text');

    expect(IdempotencyKey::query()->count())->toBe(0);
});

test('Bluesky DM with media is 422 before sending', function (): void {
    [, $workspace, $token] = issuedKey('write');
    $seed = conversationsApiSeed($workspace, Platform::Bluesky);
    $media = PostMedia::factory()->create(['workspace_id' => $workspace->id]);
    conversationsApiConnector()->shouldReceive('sendMessage')->never();

    $this->withToken($token)->postJson("/api/v1/conversations/{$seed['conversation']->id}/messages", ['text' => 'look', 'media_ids' => [$media->id]])
        ->assertUnprocessable()->assertJsonValidationErrors('media_ids');

    expect($media->fresh()->direct_message_id)->toBeNull()
        ->and(DirectMessage::withoutGlobalScopes()->count())->toBe(0);
});

test('closed window is 409 and releases the key', function (): void {
    [, $workspace, $token] = issuedKey('write');
    $seed = conversationsApiSeed($workspace, Platform::Instagram, ['messaging_window_expires_at' => now()->subMinute()]);
    conversationsApiConnector()->shouldReceive('sendMessage')->never();
    $url = "/api/v1/conversations/{$seed['conversation']->id}/messages";

    $this->withToken($token)->withHeader('Idempotency-Key', 'w-1')->postJson($url, ['text' => 'hi'])
        ->assertStatus(409)->assertExactJson(['status' => 'unsupported', 'message' => 'The 24-hour reply window has closed.']);

    expect(IdempotencyKey::query()->count())->toBe(0);

    $this->withToken($token)->withHeader('Idempotency-Key', 'w-1')->postJson($url, ['text' => 'hi'])
        ->assertStatus(409)->assertHeaderMissing('Idempotent-Replayed');
});

test('Retry-After passes through on rate limit', function (): void {
    [, $workspace, $token] = issuedKey('write');
    $seed = conversationsApiSeed($workspace);
    conversationsApiConnector()->shouldReceive('sendMessage')->twice()
        ->andReturn(MessageSendResult::rateLimited('slow down', 120), MessageSendResult::failed('boom'));
    $url = "/api/v1/conversations/{$seed['conversation']->id}/messages";

    $this->withToken($token)->withHeader('Idempotency-Key', 'rl-1')->postJson($url, ['text' => 'hi'])
        ->assertStatus(429)->assertHeader('Retry-After', '120')
        ->assertJson(['status' => 'rate_limited', 'message' => 'slow down']);

    expect(IdempotencyKey::query()->count())->toBe(0);

    $failed = $this->withToken($token)->withHeader('Idempotency-Key', 'rl-1')->postJson($url, ['text' => 'hi'])
        ->assertStatus(502)->assertHeaderMissing('Retry-After');

    expect($failed->json('message'))->toContain('check the conversation');

    $this->withToken($token)->withHeader('Idempotency-Key', 'rl-1')->postJson($url, ['text' => 'hi'])
        ->assertStatus(502)->assertHeader('Idempotent-Replayed', 'true');
});

test('read and archive change only that conversation', function (): void {
    [, $workspace, $token] = issuedKey('write');
    $seed = conversationsApiSeed($workspace, overrides: ['unread_count' => 4]);
    $other = conversationsApiSeed($workspace, overrides: ['unread_count' => 1]);

    $this->withToken($token)->postJson("/api/v1/conversations/{$seed['conversation']->id}/read")->assertNoContent();

    expect($seed['conversation']->fresh()->unread_count)->toBe(0)
        ->and($seed['conversation']->fresh()->read_at)->not->toBeNull()
        ->and($other['conversation']->fresh()->unread_count)->toBe(1);

    $this->withToken($token)->postJson("/api/v1/conversations/{$seed['conversation']->id}/archive")->assertNoContent();

    expect($seed['conversation']->fresh()->archived_at)->not->toBeNull()
        ->and($other['conversation']->fresh()->archived_at)->toBeNull();
});

test('read-scoped key cannot send, read or archive', function (): void {
    [, $workspace, $token] = issuedKey('read');
    $seed = conversationsApiSeed($workspace, overrides: ['unread_count' => 2]);
    conversationsApiConnector()->shouldReceive('sendMessage')->never();
    $id = $seed['conversation']->id;

    $this->withToken($token)->postJson("/api/v1/conversations/{$id}/messages", ['text' => 'hi'])->assertForbidden();
    $this->withToken($token)->postJson("/api/v1/conversations/{$id}/read")->assertForbidden();
    $this->withToken($token)->postJson("/api/v1/conversations/{$id}/archive")->assertForbidden();

    expect($seed['conversation']->fresh()->unread_count)->toBe(2);
});

test('messages disabled returns 404', function (): void {
    [, $workspace, $token] = issuedKey('write');
    $seed = conversationsApiSeed($workspace);
    app(InstanceSettings::class)->update(['messages_enabled' => false]);
    conversationsApiConnector()->shouldReceive('sendMessage')->never();
    $id = $seed['conversation']->id;

    $this->withToken($token)->getJson('/api/v1/conversations')->assertNotFound();
    $this->withToken($token)->getJson("/api/v1/conversations/{$id}/messages")->assertNotFound();
    $this->withToken($token)->postJson("/api/v1/conversations/{$id}/messages", ['text' => 'hi'])->assertNotFound();
    $this->withToken($token)->postJson("/api/v1/conversations/{$id}/read")->assertNotFound();
    $this->withToken($token)->postJson("/api/v1/conversations/{$id}/archive")->assertNotFound()
        ->assertJsonPath('message', 'Direct messages are disabled on this instance.');
});

test('cross-workspace conversation is 404', function (): void {
    [, , $token] = issuedKey('write');
    $foreign = conversationsApiSeed(Workspace::factory()->create(), overrides: ['unread_count' => 2]);
    conversationsApiConnector()->shouldReceive('sendMessage')->never();
    $id = $foreign['conversation']->id;

    $this->withToken($token)->getJson("/api/v1/conversations/{$id}/messages")->assertNotFound();
    $this->withToken($token)->postJson("/api/v1/conversations/{$id}/messages", ['text' => 'hi'])->assertNotFound();
    $this->withToken($token)->postJson("/api/v1/conversations/{$id}/read")->assertNotFound();
    $this->withToken($token)->postJson("/api/v1/conversations/{$id}/archive")->assertNotFound();
    $this->withToken($token)->getJson('/api/v1/conversations/not-a-uuid/messages')->assertNotFound();

    expect($foreign['conversation']->fresh()->unread_count)->toBe(2)
        ->and($foreign['conversation']->fresh()->archived_at)->toBeNull();
});

test('openapi documents the conversation endpoints with Idempotency-Key on writes', function (): void {
    $paths = $this->getJson('/api/v1/openapi.json')->json('paths');

    expect($paths)->toHaveKeys(['/conversations', '/conversations/{id}/messages', '/conversations/{id}/read', '/conversations/{id}/archive']);

    $sendParameters = collect($paths['/conversations/{id}/messages']['post']['parameters'] ?? [])->pluck('name');
    $listParameters = collect($paths['/conversations']['get']['parameters'] ?? [])->pluck('name');

    expect($sendParameters)->toContain('Idempotency-Key')
        ->and($listParameters)->not->toContain('Idempotency-Key');
});

test('conversation and message lists reject cursors they did not issue with 422', function (): void {
    [, $workspace, $token] = issuedKey('read');
    $seed = conversationsApiSeed($workspace);
    $messagesUrl = "/api/v1/conversations/{$seed['conversation']->id}/messages";
    $messagesCursor = (new Cursor(['remote_created_at' => now()->toDateTimeString(), 'id' => fake()->uuid()]))->encode();
    $conversationsCursor = (new Cursor(['last_message_at' => now()->toDateTimeString(), 'id' => fake()->uuid()]))->encode();
    $analyticsCursor = (new Cursor(['published_at' => now()->toDateTimeString(), 'id' => fake()->uuid()]))->encode();
    $garbageValue = (new Cursor(['last_message_at' => 'not-a-date', 'id' => fake()->uuid()]))->encode();
    $garbageId = (new Cursor(['last_message_at' => now()->toDateTimeString(), 'id' => 'nope']))->encode();
    $extraKey = (new Cursor(['last_message_at' => now()->toDateTimeString(), 'id' => fake()->uuid(), 'x' => 1]))->encode();

    foreach (['not-a-cursor', $messagesCursor, $analyticsCursor, $garbageValue, $garbageId, $extraKey] as $cursor) {
        $this->withToken($token)->getJson('/api/v1/conversations?cursor='.$cursor)
            ->assertUnprocessable()->assertJsonValidationErrors(['cursor' => 'This cursor was not issued by this list.']);
    }

    foreach (['not-a-cursor', $conversationsCursor, $analyticsCursor] as $cursor) {
        $this->withToken($token)->getJson($messagesUrl.'?cursor='.$cursor)
            ->assertUnprocessable()->assertJsonValidationErrors(['cursor' => 'This cursor was not issued by this list.']);
    }

    $this->withToken($token)->getJson('/api/v1/conversations?cursor='.$conversationsCursor)->assertOk();
    $this->withToken($token)->getJson($messagesUrl.'?cursor='.$messagesCursor)->assertOk();
});
