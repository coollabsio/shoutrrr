<?php

declare(strict_types=1);

use App\Dto\Engagement\FetchedReply;
use App\Dto\Engagement\ReplyFetchResult;
use App\Dto\Messaging\FetchedConversation;
use App\Dto\Messaging\FetchedMessage;
use App\Enums\MessageDirection;
use App\Enums\Platform;
use App\Models\ConnectedAccount;
use App\Models\PostTarget;
use App\Services\Engagement\ReplyPersister;
use App\Services\Messaging\MessagePersister;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;

/*
 * A store that fails for a reason other than its data (a deadlock, a lost
 * connection, a constraint) is rethrown, and reaches Sentry and failed_jobs.
 * Laravel puts the query's values into the exception, and Postgres quotes the
 * row, so neither may carry the text of a direct message or comment.
 */

const INBOX_FAULT_TEXT = 'words from a private inbox';

beforeEach(function (): void {
    leaveTestTransactionOnPostgres();
});

/**
 * The fault $store throws, checked to hide the text but keep what identifies it.
 */
function expectInboxFaultHidesText(Closure $store): void
{
    $fault = rescue($store, fn (Throwable $e): Throwable => $e, report: false);

    expect($fault)->toBeInstanceOf(QueryException::class)
        ->and($fault->getBindings())->toBe([])
        ->and(renderWebhookFault($fault))
        ->toMatch('/SQLSTATE\[(23000|23514)]/')
        ->not->toContain(INBOX_FAULT_TEXT);
}

function inboxConversation(): FetchedConversation
{
    return new FetchedConversation(
        remoteConversationId: 'convo-1',
        counterpartHandle: '@alice',
        counterpartName: 'Alice',
        counterpartAvatarUrl: null,
        counterpartRemoteId: 'did:alice',
        messagingWindowExpiresAt: null,
        messages: [new FetchedMessage('m1', MessageDirection::Inbound, 'did:alice', INBOX_FAULT_TEXT, [], CarbonImmutable::now())],
    );
}

test('a fault while storing a direct message hides its text', function (): void {
    $account = ConnectedAccount::factory()->create(['platform' => Platform::Bluesky]);
    refuseWebhookWrites('direct_messages', 'insert', INBOX_FAULT_TEXT);

    expectInboxFaultHidesText(fn () => app(MessagePersister::class)->persist($account, [inboxConversation()]));
});

test('a fault while updating a conversation hides the preview of its last message', function (): void {
    $account = ConnectedAccount::factory()->create(['platform' => Platform::Bluesky]);
    refuseWebhookWrites('conversations', 'update', INBOX_FAULT_TEXT);

    expectInboxFaultHidesText(fn () => app(MessagePersister::class)->persist($account, [inboxConversation()]));
});

test('a fault while storing a comment hides its text', function (): void {
    $target = PostTarget::factory()->create(['remote_id' => 'post-1']);
    refuseWebhookWrites('post_target_replies', 'insert', INBOX_FAULT_TEXT);

    expectInboxFaultHidesText(fn () => app(ReplyPersister::class)->persist($target, ReplyFetchResult::ok([
        new FetchedReply('reply-1', null, 'post-1', '@fan', 'Fan', null, INBOX_FAULT_TEXT, CarbonImmutable::now()->subMinute()),
    ])));
});
