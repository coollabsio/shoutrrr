<?php

declare(strict_types=1);

use App\Dto\Messaging\FetchedConversation;
use App\Dto\Messaging\FetchedMessage;
use App\Enums\MessageDirection;
use App\Events\DirectMessageReceived;
use App\Jobs\DeliverWebhook;
use App\Models\ConnectedAccount;
use App\Models\Conversation;
use App\Models\DirectMessage;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Services\Messaging\MessagePersister;
use App\Services\Webhooks\WebhookDispatcher;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    Queue::fake([DeliverWebhook::class]);
    $this->freezeSecond();
});

/** An account whose workspace has a webhook added 30 days ago. */
function messagedAccount(): ConnectedAccount
{
    $account = ConnectedAccount::factory()->bluesky()->create();
    Webhook::factory()->create(['workspace_id' => $account->workspace_id, 'created_at' => now()->subDays(30)]);

    return $account;
}

/** @param list<array<string, mixed>> $attachments */
function fetchedDm(string $id, ?CarbonImmutable $at, MessageDirection $direction = MessageDirection::Inbound, array $attachments = []): FetchedMessage
{
    return new FetchedMessage($id, $direction, 'did:alice', "text of {$id}", $attachments, $at);
}

function importDms(ConnectedAccount $account, string $conversation, FetchedMessage ...$messages): int
{
    return app(MessagePersister::class)->persist($account, [new FetchedConversation(
        remoteConversationId: $conversation,
        counterpartHandle: '@alice.test',
        counterpartName: 'Alice',
        counterpartAvatarUrl: 'https://img.example/alice.jpg',
        counterpartRemoteId: 'did:alice',
        messagingWindowExpiresAt: null,
        messages: array_values($messages),
    )]);
}

function hoursAgo(int $hours): CarbonImmutable
{
    return CarbonImmutable::now()->subHours($hours);
}

/** @return list<string> the texts of every message sent to a webhook */
function sentDmTexts(): array
{
    return array_values(WebhookDelivery::query()->get()
        ->map(fn (WebhookDelivery $delivery): string => webhookBody($delivery)['data']['text'])
        ->sort()
        ->all());
}

test('a new message is sent with its conversation and account', function (): void {
    $account = messagedAccount();

    importDms($account, 'c1', fetchedDm('m1', hoursAgo(1), attachments: [
        ['kind' => 'image', 'mime' => 'image/jpeg', 'alt_text' => 'A cat', 'url' => 'https://cdn.example/cat.jpg', 'preview_url' => 'https://cdn.example/cat-small.jpg', 'payload' => ['token' => 'secret']],
    ]));

    $message = DirectMessage::query()->sole();
    expect(webhookBody(WebhookDelivery::query()->sole()))->toBe([
        'type' => 'message.received',
        'timestamp' => now()->toIso8601String(),
        'workspace_id' => $account->workspace_id,
        'data' => [
            'id' => $message->id,
            'direction' => 'inbound',
            'text' => 'text of m1',
            'attachments' => [['kind' => 'image', 'mime' => 'image/jpeg', 'alt_text' => 'A cat']],
            'created_at' => hoursAgo(1)->toIso8601String(),
            'is_ours' => false,
            'send_status' => null,
            'conversation_id' => $message->conversation_id,
            'connected_account_id' => $account->id,
            'platform' => 'bluesky',
            'counterpart' => ['handle' => '@alice.test', 'name' => 'Alice', 'avatar_url' => 'https://img.example/alice.jpg'],
        ],
    ]);
});

test('a first import sends only the last 24 hours', function (): void {
    $inserted = importDms(messagedAccount(), 'c1',
        fetchedDm('1h', hoursAgo(1)),
        fetchedDm('23h', hoursAgo(23)),
        fetchedDm('25h', hoursAgo(25)),
        fetchedDm('undated', null),
    );

    expect(sentDmTexts())->toBe(['text of 1h', 'text of 23h'])
        ->and($inserted)->toBe(4)
        ->and(DirectMessage::query()->count())->toBe(4);
});

test('an old conversation surfacing later is treated the same', function (): void {
    $account = messagedAccount();
    importDms($account, 'known', fetchedDm('first', hoursAgo(48)));

    importDms($account, 'surfaced',
        fetchedDm('1h', hoursAgo(1)),
        fetchedDm('23h', hoursAgo(23)),
        fetchedDm('25h', hoursAgo(25)),
        fetchedDm('undated', null),
    );

    expect(sentDmTexts())->toBe(['text of 1h', 'text of 23h']);
});

test('a known conversation sends everything new, even 3 days old', function (): void {
    $account = messagedAccount();
    importDms($account, 'c1', fetchedDm('first', hoursAgo(96)));

    importDms($account, 'c1', fetchedDm('first', hoursAgo(96)), fetchedDm('3 days', hoursAgo(72)), fetchedDm('undated', null));
    importDms($account, 'c1', fetchedDm('3 days', hoursAgo(72)));

    expect(sentDmTexts())->toBe(['text of 3 days', 'text of undated']);
});

test('a first import that fails half way sends its last 24 hours once, across both runs', function (): void {
    $account = messagedAccount();
    $messages = [fetchedDm('1h', hoursAgo(1)), fetchedDm('old 1', hoursAgo(500)), fetchedDm('2h', hoursAgo(2)), fetchedDm('old 2', hoursAgo(400))];
    failNthInsert(DirectMessage::class, 3);

    expect(fn () => importDms($account, 'c1', ...$messages))->toThrow(RuntimeException::class, 'insert 3 failed');
    expect(sentDmTexts())->toBe(['text of 1h'])
        ->and(DirectMessage::query()->count())->toBe(2);

    importDms($account, 'c1', ...$messages);

    expect(sentDmTexts())->toBe(['text of 1h', 'text of 2h'])
        ->and(DirectMessage::query()->count())->toBe(4);
});

test('messages stored in a known conversation before an import fails are sent once', function (): void {
    $account = messagedAccount();
    importDms($account, 'c1', fetchedDm('first', hoursAgo(96)));
    $messages = [fetchedDm('m1', hoursAgo(72)), fetchedDm('m2', hoursAgo(71)), fetchedDm('m3', hoursAgo(70))];
    failNthInsert(DirectMessage::class, 3);

    expect(fn () => importDms($account, 'c1', ...$messages))->toThrow(RuntimeException::class, 'insert 3 failed');
    expect(sentDmTexts())->toBe(['text of m1', 'text of m2']);

    importDms($account, 'c1', ...$messages);

    expect(sentDmTexts())->toBe(['text of m1', 'text of m2', 'text of m3'])
        ->and(DirectMessage::query()->count())->toBe(4);
});

test('a message another worker stores first is not sent by this one', function (): void {
    $account = messagedAccount();
    importDms($account, 'c1');
    $other = DirectMessage::factory()->for(Conversation::query()->sole())->make(['workspace_id' => $account->workspace_id, 'remote_message_id' => 'm1']);
    storeAfterLookup('direct_messages', $other);

    $inserted = importDms($account, 'c1', fetchedDm('m1', hoursAgo(1)));

    expect($inserted)->toBe(0)
        ->and(DirectMessage::query()->sole()->id)->toBe($other->id)
        ->and(WebhookDelivery::query()->count())->toBe(0);
});

test('a message older than the webhook is not sent', function (): void {
    $account = messagedAccount();
    importDms($account, 'c1', fetchedDm('first', hoursAgo(96)));
    Webhook::query()->update(['created_at' => now()->subHours(2)]);

    importDms($account, 'c1', fetchedDm('3h', hoursAgo(3)), fetchedDm('1h', hoursAgo(1)));

    expect(sentDmTexts())->toBe(['text of 1h']);
});

test('outbound messages are never sent', function (): void {
    $account = messagedAccount();

    importDms($account, 'c1', fetchedDm('ours', hoursAgo(1), MessageDirection::Outbound));
    importDms($account, 'c1', fetchedDm('ours too', hoursAgo(1), MessageDirection::Outbound));
    DirectMessageReceived::dispatch(DirectMessage::query()->firstOrFail(), false);

    expect(DirectMessage::query()->count())->toBe(2)
        ->and(WebhookDelivery::query()->count())->toBe(0);
});

test('messages imported inside a transaction are sent only after it commits', function (): void {
    $account = messagedAccount();

    DB::transaction(function () use ($account): void {
        importDms($account, 'c1', fetchedDm('kept', hoursAgo(1)));
        expect(WebhookDelivery::query()->count())->toBe(0);
    });
    rescue(fn () => DB::transaction(function () use ($account): void {
        importDms($account, 'c1', fetchedDm('undone', hoursAgo(1)));
        throw new RuntimeException('undo');
    }), report: false);

    expect(sentDmTexts())->toBe(['text of kept']);
});

test('a throwing webhook layer still stores messages', function (): void {
    Exceptions::fake();
    $account = messagedAccount();
    app()->bind(WebhookDispatcher::class, fn () => throw new RuntimeException('webhooks are broken'));

    $inserted = importDms($account, 'c1', fetchedDm('m1', hoursAgo(2)), fetchedDm('m2', hoursAgo(1)));
    $conversation = Conversation::query()->sole();

    expect($inserted)->toBe(2)
        ->and(DirectMessage::query()->count())->toBe(2)
        ->and($conversation->last_message_preview)->toBe('text of m2')
        ->and($conversation->unread_count)->toBe(2)
        ->and(WebhookDelivery::query()->count())->toBe(0);
    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'webhooks are broken');
    Exceptions::assertReportedCount(2);
});
