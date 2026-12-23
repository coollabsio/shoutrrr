<?php

declare(strict_types=1);

use App\Enums\Platform;
use App\Events\DirectMessageReceived;
use App\Jobs\FetchAccountMessages;
use App\Models\ConnectedAccount;
use App\Models\ConnectedAccountSecret;
use App\Models\Conversation;
use App\Models\DirectMessage;
use App\Services\Atproto\DPoP;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

beforeEach(fn () => config()->set('messages.enabled', true));

test('job persists fetched dms for a consented account', function () {
    Http::fake([
        '*/xrpc/chat.bsky.convo.listConvos*' => Http::response(['convos' => [[
            'id' => 'c1', 'members' => [['did' => 'did:me'], ['did' => 'did:alice', 'handle' => 'alice.test']],
        ]]]),
        '*/xrpc/chat.bsky.convo.getMessages*' => Http::response(['messages' => [
            ['id' => 'm1', 'text' => 'hi', 'sender' => ['did' => 'did:alice'], 'sentAt' => '2026-07-20T10:00:00Z'],
        ]]),
    ]);

    $account = ConnectedAccount::factory()->bluesky()->create([
        'platform' => Platform::Bluesky,
        'remote_account_id' => 'did:me',
        'capabilities' => ['dm_enabled' => true],
    ]);

    // No refresh_token/app_password means TokenManager::fresh() can't refresh or
    // re-login over the network — it falls back to the stored session as-is, which
    // already carries a usable accessJwt for the connector.
    ConnectedAccountSecret::factory()->create([
        'connected_account_id' => $account->id,
        'app_password' => null,
        'session' => ['accessJwt' => 'jwt', 'pds' => 'https://bsky.social'],
    ]);

    FetchAccountMessages::dispatchSync($account);

    expect(Conversation::withoutGlobalScopes()->count())->toBe(1);
    expect(DirectMessage::withoutGlobalScopes()->count())->toBe(1);
});

test('job skips accounts without dm consent', function () {
    $account = ConnectedAccount::factory()->create(['platform' => Platform::Bluesky, 'capabilities' => []]);

    FetchAccountMessages::dispatchSync($account);

    expect(Conversation::withoutGlobalScopes()->count())->toBe(0);
});

test('job skips bluesky oauth accounts, which have no chat scope', function () {
    // Regression: the poll refreshed the single-use OAuth token every run only for
    // the connector to report DMs unsupported for OAuth sessions.
    Http::fake();
    $account = ConnectedAccount::factory()->bluesky()->create([
        'auth_method' => 'oauth',
        'token_expires_at' => now()->subMinute(),
        'capabilities' => ['dm_enabled' => true],
    ]);
    ConnectedAccountSecret::factory()->create([
        'connected_account_id' => $account->id,
        'refresh_token' => 'old-refresh',
        'session' => [
            'token_endpoint' => 'https://auth.example/oauth/token',
            'client_id' => 'https://app.example/oauth/bluesky/client-metadata.json',
            'dpop_private_jwk' => app(DPoP::class)->generateKey(),
        ],
    ]);

    FetchAccountMessages::dispatchSync($account);

    Http::assertNothingSent();
    expect($account->secret->refresh()->refresh_token)->toBe('old-refresh');
});

/** An X account whose stored token is still valid, so no refresh call is made. */
function dmPolledXAccount(): ConnectedAccount
{
    $account = ConnectedAccount::factory()->create([
        'platform' => Platform::X,
        'remote_account_id' => '123',
        'token_expires_at' => now()->addDay(),
        'capabilities' => ['dm_enabled' => true],
    ]);
    ConnectedAccountSecret::factory()->create(['connected_account_id' => $account->id, 'access_token' => 'tok']);

    return $account;
}

/**
 * Serve X's DM events the way X does: newest first, only those created at or
 * after `start_time`. An event with `visible` is not listed before that moment
 * (X's lag, or our clock running ahead of X's). Events are read from $inbox on
 * each call, so a test can add one mid-run.
 *
 * @param  ArrayObject<int, array{id: string, conversation: string, at: CarbonImmutable, visible?: CarbonImmutable}>  $inbox
 */
function serveXDmEvents(ArrayObject $inbox, ?Closure $whileFetching = null): void
{
    Http::fake(['api.twitter.com/2/dm_events*' => function (Request $request) use ($inbox, $whileFetching) {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $startTime = isset($query['start_time']) ? CarbonImmutable::parse((string) $query['start_time']) : null;

        $events = collect($inbox->getArrayCopy())
            ->filter(fn (array $event): bool => ($startTime === null || $event['at']->gte($startTime))
                && ($event['visible'] ?? $event['at'])->lte(CarbonImmutable::now()))
            ->sortByDesc(fn (array $event): int => $event['at']->getTimestamp())
            ->map(fn (array $event): array => [
                'id' => $event['id'],
                'event_type' => 'MessageCreate',
                'text' => "text of {$event['id']}",
                'sender_id' => '999',
                'dm_conversation_id' => $event['conversation'],
                'created_at' => $event['at']->toIso8601ZuluString(),
            ])
            ->values()
            ->all();

        if ($whileFetching !== null) {
            $whileFetching();
        }

        return Http::response([
            'data' => $events,
            'includes' => ['users' => [['id' => '999', 'username' => 'alice', 'name' => 'Alice']]],
            'meta' => [],
        ]);
    }]);
}

test('a dm import that fails part way leaves the next poll able to fetch what it missed', function () {
    $this->freezeSecond();
    $account = dmPolledXAccount();

    // X lists the newer message, in another conversation, first.
    $inbox = new ArrayObject([
        ['id' => 'older', 'conversation' => '999-123', 'at' => CarbonImmutable::now()->subMinutes(10)],
        ['id' => 'newer', 'conversation' => '123-888', 'at' => CarbonImmutable::now()->subMinutes(5)],
    ]);
    serveXDmEvents($inbox);
    failNthInsert(DirectMessage::class, 2);

    expect(fn () => FetchAccountMessages::dispatchSync($account))->toThrow(RuntimeException::class, 'insert 2 failed');
    expect(DirectMessage::withoutGlobalScopes()->pluck('remote_message_id')->all())->toBe(['newer']);
    // Left unstamped, so the account stays due and the next tick tries again.
    expect(Conversation::withoutGlobalScopes()->whereNotNull('last_synced_at')->count())->toBe(0);

    $this->travel(31)->minutes();
    FetchAccountMessages::dispatchSync($account);

    expect(DirectMessage::withoutGlobalScopes()->pluck('remote_message_id')->sort()->values()->all())->toBe(['newer', 'older']);
});

test('a dm sent while a poll is under way is fetched by the next poll', function () {
    $this->freezeSecond();
    $account = dmPolledXAccount();
    $pollStartedAt = CarbonImmutable::now();

    $inbox = new ArrayObject([
        ['id' => 'before', 'conversation' => '999-123', 'at' => $pollStartedAt->subMinute()],
    ]);

    // X answers as of the moment it got the request; a message sent a moment
    // later is not in that answer, and the run is still storing when it lands.
    serveXDmEvents($inbox, function () use ($inbox, $pollStartedAt): void {
        if ($inbox->count() === 1) {
            $inbox->append(['id' => 'during', 'conversation' => '999-123', 'at' => $pollStartedAt->addSeconds(2)]);
            $this->travelTo($pollStartedAt->addSeconds(5));
        }
    });

    FetchAccountMessages::dispatchSync($account);
    expect(DirectMessage::withoutGlobalScopes()->pluck('remote_message_id')->all())->toBe(['before']);

    $this->travel(31)->minutes();
    FetchAccountMessages::dispatchSync($account);

    expect(DirectMessage::withoutGlobalScopes()->pluck('remote_message_id')->sort()->values()->all())->toBe(['before', 'during']);
});

test('a dm that can never be stored is skipped and the rest of the inbox still arrives', function () {
    $this->freezeSecond();
    Log::spy();
    $account = dmPolledXAccount();

    serveXDmEvents(new ArrayObject([
        ['id' => 'unstorable', 'conversation' => '999-123', 'at' => CarbonImmutable::now()->subMinutes(10)],
        ['id' => 'after-it', 'conversation' => '999-123', 'at' => CarbonImmutable::now()->subMinutes(7)],
        ['id' => 'elsewhere', 'conversation' => '123-888', 'at' => CarbonImmutable::now()->subMinutes(5)],
    ]));
    failInsertsWithDataError(DirectMessage::class, 'remote_message_id', 'unstorable');

    FetchAccountMessages::dispatchSync($account);

    expect(DirectMessage::withoutGlobalScopes()->pluck('remote_message_id')->sort()->values()->all())->toBe(['after-it', 'elsewhere']);
    expect(Conversation::withoutGlobalScopes()->whereNull('last_synced_at')->count())->toBe(0);
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $message === 'messages.fetch.skipped'
        && $context['remote_message_id'] === 'unstorable'
        && $context['sqlstate'] === '22001'
        && ! str_contains(json_encode($context, JSON_THROW_ON_ERROR), 'text of'));
});

test('a dm x lists only after the poll that should have seen it is fetched by the next poll, and others are not announced again', function () {
    $this->freezeSecond();
    $account = dmPolledXAccount();

    serveXDmEvents(new ArrayObject([
        ['id' => 'early', 'conversation' => '999-123', 'at' => CarbonImmutable::now()->subMinute()],
        ['id' => 'late', 'conversation' => '999-123', 'at' => CarbonImmutable::now()->subSeconds(10), 'visible' => CarbonImmutable::now()->addSeconds(5)],
    ]));

    FetchAccountMessages::dispatchSync($account);
    expect(DirectMessage::withoutGlobalScopes()->pluck('remote_message_id')->all())->toBe(['early']);

    $this->travel(31)->minutes();
    Event::fake([DirectMessageReceived::class]);
    FetchAccountMessages::dispatchSync($account);

    expect(DirectMessage::withoutGlobalScopes()->pluck('remote_message_id')->sort()->values()->all())->toBe(['early', 'late']);
    Event::assertDispatchedTimes(DirectMessageReceived::class, 1);
    Event::assertDispatched(DirectMessageReceived::class, fn (DirectMessageReceived $event): bool => $event->message->remote_message_id === 'late');
});
