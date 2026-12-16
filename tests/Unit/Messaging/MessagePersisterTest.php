<?php

use App\Dto\Messaging\FetchedConversation;
use App\Dto\Messaging\FetchedMessage;
use App\Enums\MessageDirection;
use App\Enums\Platform;
use App\Models\ConnectedAccount;
use App\Models\Conversation;
use App\Models\DirectMessage;
use App\Services\Messaging\MessagePersister;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

function fetchedConvo(array $overrides = []): FetchedConversation
{
    return new FetchedConversation(
        remoteConversationId: $overrides['id'] ?? 'convo-1',
        counterpartHandle: '@alice',
        counterpartName: 'Alice',
        counterpartAvatarUrl: null,
        counterpartRemoteId: 'did:alice',
        messagingWindowExpiresAt: $overrides['window'] ?? null,
        messages: $overrides['messages'] ?? [
            new FetchedMessage('m1', MessageDirection::Inbound, 'did:alice', 'hi', [], now()->toImmutable()),
        ],
    );
}

test('persist inserts conversation and messages and returns inbound count', function () {
    $account = ConnectedAccount::factory()->create(['platform' => Platform::Bluesky]);

    $inserted = app(MessagePersister::class)->persist($account, [fetchedConvo()]);

    expect($inserted)->toBe(1);
    $convo = Conversation::withoutGlobalScopes()->first();
    expect($convo->remote_conversation_id)->toBe('convo-1');
    expect($convo->unread_count)->toBe(1);
    expect($convo->last_message_preview)->toBe('hi');
    expect(DirectMessage::withoutGlobalScopes()->count())->toBe(1);
});

test('persist is idempotent on remote_message_id', function () {
    $account = ConnectedAccount::factory()->create(['platform' => Platform::Bluesky]);
    $persister = app(MessagePersister::class);

    $persister->persist($account, [fetchedConvo()]);
    $second = $persister->persist($account, [fetchedConvo()]);

    expect($second)->toBe(0);
    expect(DirectMessage::withoutGlobalScopes()->count())->toBe(1);
});

test('persist copies meta window and does not count outbound as unread', function () {
    $account = ConnectedAccount::factory()->create(['platform' => Platform::Instagram]);
    $window = now()->addHours(24)->toImmutable();

    app(MessagePersister::class)->persist($account, [fetchedConvo([
        'window' => $window,
        'messages' => [
            new FetchedMessage('in-1', MessageDirection::Inbound, 'igsid', 'hey', [], now()->toImmutable()),
            new FetchedMessage('out-1', MessageDirection::Outbound, 'us', 'hello back', [], now()->toImmutable()),
        ],
    ])]);

    $convo = Conversation::withoutGlobalScopes()->first();
    expect($convo->unread_count)->toBe(1);
    expect($convo->messaging_window_expires_at->timestamp)->toBe($window->timestamp);
});

test('persist preserves counterpart fields when a re-poll returns them null', function () {
    $account = ConnectedAccount::factory()->create(['platform' => Platform::X]);
    $persister = app(MessagePersister::class);

    $persister->persist($account, [fetchedConvo()]);

    // Simulate an outbound-only X re-poll: the connector derives the
    // counterpart from inbound senders, so it resolves to null when only our
    // own dm_event came back.
    $persister->persist($account, [new FetchedConversation(
        remoteConversationId: 'convo-1',
        counterpartHandle: null,
        counterpartName: null,
        counterpartAvatarUrl: null,
        counterpartRemoteId: null,
        messagingWindowExpiresAt: null,
        messages: [
            new FetchedMessage('m2', MessageDirection::Outbound, 'us', 'thanks', [], now()->toImmutable()),
        ],
    )]);

    $convo = Conversation::withoutGlobalScopes()->first();
    expect($convo->counterpart_handle)->toBe('@alice');
    expect($convo->counterpart_name)->toBe('Alice');
    expect($convo->counterpart_remote_id)->toBe('did:alice');
});

test('a resync does not wipe the attachments recorded for a message we sent', function (): void {
    $account = ConnectedAccount::factory()->create(['platform' => Platform::X]);
    $conversation = Conversation::factory()->for($account, 'account')->create([
        'workspace_id' => $account->workspace_id,
        'platform' => Platform::X,
        'remote_conversation_id' => 'c-1',
    ]);

    // What MessagingController::respond() wrote for an outbound message.
    $ours = DirectMessage::withoutGlobalScopes()->create([
        'workspace_id' => $account->workspace_id,
        'conversation_id' => $conversation->id,
        'remote_message_id' => 'evt-1',
        'direction' => MessageDirection::Outbound,
        'author_remote_id' => $account->remote_account_id,
        'text' => 'look',
        'attachments' => [['kind' => 'image', 'url' => '/x.jpg', 'mime' => 'image/jpeg', 'alt_text' => null]],
        'remote_created_at' => now(),
        'is_ours' => true,
    ]);

    // The next fetch returns the same event; no connector parses attachments,
    // so it arrives with an empty list.
    app(MessagePersister::class)->persist($account, [new FetchedConversation(
        remoteConversationId: 'c-1',
        counterpartHandle: '@them',
        counterpartName: 'Them',
        counterpartAvatarUrl: null,
        counterpartRemoteId: 'them-1',
        messagingWindowExpiresAt: null,
        messages: [new FetchedMessage(
            remoteMessageId: 'evt-1',
            direction: MessageDirection::Outbound,
            authorRemoteId: $account->remote_account_id,
            text: 'look',
            attachments: [],
            remoteCreatedAt: CarbonImmutable::now(),
        )],
    )]);

    expect($ours->refresh()->attachments)->toHaveCount(1);
});

test('an undated message never becomes the latest one', function () {
    $account = ConnectedAccount::factory()->create();
    $orders = [];
    DB::listen(function (QueryExecuted $query) use (&$orders): void {
        if (preg_match('/from direct_messages.* order by (.+) limit 1$/', unquotedSql($query->sql), $match) === 1) {
            $orders[] = $match[1];
        }
    });

    app(MessagePersister::class)->persist($account, [fetchedConvo(['messages' => [
        new FetchedMessage('undated', MessageDirection::Inbound, 'them', 'undated', [], null),
        new FetchedMessage('dated', MessageDirection::Inbound, 'them', 'dated', [], CarbonImmutable::now()->subDay()),
    ]])]);

    expect(Conversation::withoutGlobalScopes()->sole()->last_message_preview)->toBe('dated')
        // SQLite and MySQL sort nulls last here anyway; Postgres needs to be told.
        ->and($orders)->toBe(['remote_created_at is null, remote_created_at desc']);
});

test('a conversation and message whose fields do not fit their columns are stored made to fit', function () {
    $this->freezeSecond();
    $account = ConnectedAccount::factory()->create(['platform' => Platform::Bluesky]);

    app(MessagePersister::class)->persist($account, [new FetchedConversation(
        remoteConversationId: 'convo-1',
        counterpartHandle: '@'.str_repeat('h', 300),
        counterpartName: 'Z'.str_repeat("\u{0301}", 300),
        counterpartAvatarUrl: 'https://cdn.example/'.str_repeat('a', 300),
        counterpartRemoteId: 'did:alice',
        messagingWindowExpiresAt: null,
        messages: [new FetchedMessage('m1', MessageDirection::Inbound, 'did:alice', str_repeat('é', 40_000), [], CarbonImmutable::parse('2099-01-01T00:00:00Z'))],
    )]);

    $conversation = Conversation::withoutGlobalScopes()->sole();
    expect(mb_strlen((string) $conversation->counterpart_handle))->toBe(255);
    expect(mb_strlen((string) $conversation->counterpart_name))->toBe(255);
    expect($conversation->counterpart_avatar_url)->toBeNull();

    $message = DirectMessage::withoutGlobalScopes()->sole();
    expect(strlen((string) $message->text))->toBeLessThanOrEqual(65_535);
    expect($message->remote_created_at->toIso8601String())->toBe(now()->toIso8601String());
});

test('a message dated in the future is stored at the fetch time and keeps that date on later polls', function () {
    $this->freezeSecond();
    $account = ConnectedAccount::factory()->create(['platform' => Platform::Bluesky]);
    $persister = app(MessagePersister::class);
    $firstFetch = CarbonImmutable::now();
    $convo = fn (): FetchedConversation => fetchedConvo(['messages' => [
        new FetchedMessage('m1', MessageDirection::Inbound, 'did:alice', 'hi', [], CarbonImmutable::parse('2030-01-01T00:00:00Z')),
    ]]);

    $persister->persist($account, [$convo()], $firstFetch);
    expect(DirectMessage::withoutGlobalScopes()->sole()->remote_created_at->toIso8601String())->toBe($firstFetch->toIso8601String());

    $persister->persist($account, [$convo()], $firstFetch->addHour());

    expect(DirectMessage::withoutGlobalScopes()->sole()->remote_created_at->toIso8601String())->toBe($firstFetch->toIso8601String());
});

test('a conversation the database refuses is skipped with its messages, and the others are stored and stamped', function () {
    Log::spy();
    $account = ConnectedAccount::factory()->create(['platform' => Platform::Bluesky]);
    failInsertsWithDataError(Conversation::class, 'remote_conversation_id', 'refused');

    app(MessagePersister::class)->persist($account, [
        fetchedConvo(['id' => 'refused']),
        fetchedConvo(['id' => 'fine', 'messages' => [new FetchedMessage('m2', MessageDirection::Inbound, 'did:alice', 'hey', [], now()->toImmutable())]]),
    ]);

    expect(Conversation::withoutGlobalScopes()->pluck('remote_conversation_id')->all())->toBe(['fine'])
        ->and(Conversation::withoutGlobalScopes()->sole()->last_synced_at)->not->toBeNull()
        ->and(DirectMessage::withoutGlobalScopes()->pluck('remote_message_id')->all())->toBe(['m2']);
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $message === 'messages.fetch.skipped'
        && $context['remote_conversation_id'] === 'refused');
});

test('a conversation refused by the real column limit is skipped with its messages', function () {
    Log::spy();
    $account = ConnectedAccount::factory()->create(['platform' => Platform::Bluesky]);
    $tooLong = new FetchedConversation(
        remoteConversationId: 'refused',
        counterpartHandle: '@alice',
        counterpartName: 'Alice',
        counterpartAvatarUrl: null,
        counterpartRemoteId: 'did:'.str_repeat('a', 300),
        messagingWindowExpiresAt: null,
        messages: [new FetchedMessage('m1', MessageDirection::Inbound, 'did:alice', 'hi', [], now()->toImmutable())],
    );

    app(MessagePersister::class)->persist($account, [
        $tooLong,
        fetchedConvo(['id' => 'fine', 'messages' => [new FetchedMessage('m2', MessageDirection::Inbound, 'did:alice', 'hey', [], now()->toImmutable())]]),
    ]);

    expect(Conversation::withoutGlobalScopes()->pluck('remote_conversation_id')->all())->toBe(['fine'])
        ->and(DirectMessage::withoutGlobalScopes()->pluck('remote_message_id')->all())->toBe(['m2']);
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $message === 'messages.fetch.skipped'
        && $context['remote_conversation_id'] === 'refused'
        && $context['sqlstate'] === '22001');
})->skip(fn (): bool => DB::getDriverName() === 'sqlite', 'SQLite enforces no column length and raises no SQLSTATE class 22 at all.');
