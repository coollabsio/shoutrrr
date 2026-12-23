<?php

use App\Enums\ConnectedAccountStatus;
use App\Enums\Platform;
use App\Enums\PostTargetStatus;
use App\Events\CommentReceived;
use App\Jobs\FetchAccountReplies;
use App\Models\ConnectedAccount;
use App\Models\ConnectedAccountSecret;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\PostTargetReply;
use App\Services\Billing\WorkspaceSubscriptionGate;
use App\Services\Engagement\EngagementConnectorRegistry;
use App\Services\Engagement\ReplyFetchCadence;
use App\Services\Engagement\ReplyPersister;
use App\Services\Publishing\TokenManager;
use App\Support\InstanceSettings;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;

function runAccountFetch(ConnectedAccount $account): void
{
    (new FetchAccountReplies($account))->handle(
        app(EngagementConnectorRegistry::class),
        app(TokenManager::class),
        app(ReplyPersister::class),
        app(ReplyFetchCadence::class),
        app(InstanceSettings::class),
        app(WorkspaceSubscriptionGate::class),
    );
}

function xBatchAccountWithToken(): ConnectedAccount
{
    $account = ConnectedAccount::factory()->create([
        'platform' => Platform::X,
        'handle' => '@owner',
        'status' => ConnectedAccountStatus::Active,
        'token_expires_at' => now()->addHour(),
    ]);
    ConnectedAccountSecret::factory()->create(['connected_account_id' => $account->id, 'access_token' => 'tok']);

    return $account;
}

function xTargetFor(ConnectedAccount $account, string $remoteId): PostTarget
{
    return PostTarget::factory()->for(Post::factory())->create([
        'connected_account_id' => $account->id,
        'platform' => Platform::X,
        'status' => PostTargetStatus::Published,
        'remote_id' => $remoteId,
        'remote_ids' => [$remoteId],
        'posted_at' => now()->subHours(2),
    ]);
}

test('it batches an account\'s due X targets into one call and routes replies back', function () {
    $account = xBatchAccountWithToken();
    $t500 = xTargetFor($account, '500');
    $t501 = xTargetFor($account, '501');

    Http::fake(['api.twitter.com/2/tweets/search/recent*' => Http::response([
        'data' => [
            ['id' => '900', 'text' => 'a', 'author_id' => '1', 'created_at' => '2026-07-14T10:00:00.000Z', 'conversation_id' => '500'],
            ['id' => '901', 'text' => 'b', 'author_id' => '1', 'created_at' => '2026-07-14T10:01:00.000Z', 'conversation_id' => '501'],
        ],
        'includes' => ['users' => [['id' => '1', 'username' => 'fan', 'name' => 'Fan']]],
    ])]);

    runAccountFetch($account);

    Http::assertSentCount(1);
    expect(PostTargetReply::withoutGlobalScopes()->where('post_target_id', $t500->id)->pluck('remote_reply_id')->all())->toBe(['900']);
    expect(PostTargetReply::withoutGlobalScopes()->where('post_target_id', $t501->id)->pluck('remote_reply_id')->all())->toBe(['901']);
    expect($t500->fresh()->reply_fetched_at)->not->toBeNull();
});

test('a rate-limited batch parks the account for the retry-after window', function () {
    $this->freezeTime();
    $account = xBatchAccountWithToken();
    xTargetFor($account, '500');

    Http::fake(['api.twitter.com/2/tweets/search/recent*' => Http::response(['title' => 'Too Many Requests'], 429, ['Retry-After' => '90'])]);

    runAccountFetch($account);

    $fresh = ConnectedAccount::withoutGlobalScopes()->find($account->id);
    expect($fresh->engagement_rate_limited_until->timestamp)->toBe(now()->addSeconds(90)->timestamp);
});

test('it does not fetch replies for a disabled account', function () {
    Http::preventStrayRequests();

    $account = xBatchAccountWithToken();
    $account->forceFill(['disabled_at' => now()])->save();
    xTargetFor($account, '500');

    runAccountFetch($account);

    Http::assertNothingSent();
});

/**
 * Serve X's recent search the way X does: newest first, only tweets created at
 * or after `start_time` and, with no `end_time`, at least 30 seconds before the
 * request. A reply with `visible` is not indexed before that moment. Replies are
 * read from $replies on each call, so a test can add one mid-run.
 *
 * @param  ArrayObject<int, array{id: string, conversation: string, at: CarbonImmutable, visible?: CarbonImmutable}>  $replies
 */
function serveXReplySearch(ArrayObject $replies, ?Closure $whileFetching = null): void
{
    Http::fake(['api.twitter.com/2/tweets/search/recent*' => function (Request $request) use ($replies, $whileFetching) {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $startTime = isset($query['start_time']) ? CarbonImmutable::parse((string) $query['start_time']) : null;

        $tweets = collect($replies->getArrayCopy())
            ->filter(fn (array $reply): bool => ($startTime === null || $reply['at']->gte($startTime))
                && $reply['at']->lte(CarbonImmutable::now()->subSeconds(30))
                && ($reply['visible'] ?? $reply['at'])->lte(CarbonImmutable::now()))
            ->sortByDesc(fn (array $reply): int => $reply['at']->getTimestamp())
            ->map(fn (array $reply): array => [
                'id' => $reply['id'],
                'text' => "text of {$reply['id']}",
                'author_id' => '1',
                'created_at' => $reply['at']->toIso8601ZuluString(),
                'conversation_id' => $reply['conversation'],
            ])
            ->values()
            ->all();

        if ($whileFetching !== null) {
            $whileFetching();
        }

        return Http::response([
            'data' => $tweets,
            'includes' => ['users' => [['id' => '1', 'username' => 'fan', 'name' => 'Fan']]],
            'meta' => ['result_count' => count($tweets)],
        ]);
    }]);
}

test('a reply import that fails part way leaves the next poll able to fetch what it missed', function () {
    $this->freezeSecond();
    $account = xBatchAccountWithToken();
    $account->forceFill(['token_expires_at' => now()->addMonth()])->save();
    $target = xTargetFor($account, '500');

    serveXReplySearch(new ArrayObject([
        ['id' => '901', 'conversation' => '500', 'at' => CarbonImmutable::now()->subMinutes(10)],
        ['id' => '902', 'conversation' => '500', 'at' => CarbonImmutable::now()->subMinutes(5)],
    ]));
    failNthInsert(PostTargetReply::class, 2);

    expect(fn () => runAccountFetch($account))->toThrow(RuntimeException::class, 'insert 2 failed');
    expect(PostTargetReply::withoutGlobalScopes()->count())->toBe(1);
    // Left unstamped, so the post stays due and the next tick tries again.
    expect($target->fresh()->reply_fetched_at)->toBeNull();

    $this->travel(3)->days();
    runAccountFetch($account);

    expect(PostTargetReply::withoutGlobalScopes()->where('post_target_id', $target->id)->pluck('remote_reply_id')->sort()->values()->all())
        ->toBe(['901', '902']);
});

test('a reply posted while a poll of an empty post is under way is fetched by the next poll', function () {
    $this->freezeSecond();
    $account = xBatchAccountWithToken();
    $account->forceFill(['token_expires_at' => now()->addMonth()])->save();
    $target = xTargetFor($account, '500');
    $pollStartedAt = CarbonImmutable::now();

    // X answers as of the moment it got the request; a reply posted a moment
    // later is not in that answer, and the run is still storing when it lands.
    $replies = new ArrayObject;
    serveXReplySearch($replies, function () use ($replies, $pollStartedAt): void {
        if ($replies->count() === 0) {
            $replies->append(['id' => '901', 'conversation' => '500', 'at' => $pollStartedAt->addSeconds(2)]);
            $this->travelTo($pollStartedAt->addSeconds(5));
        }
    });

    runAccountFetch($account);
    expect(PostTargetReply::withoutGlobalScopes()->count())->toBe(0);

    $this->travel(3)->days();
    runAccountFetch($account);

    expect(PostTargetReply::withoutGlobalScopes()->where('post_target_id', $target->id)->pluck('remote_reply_id')->all())->toBe(['901']);
});

test('a reply that can never be stored is skipped and the rest of the account still arrives', function () {
    $this->freezeSecond();
    Log::spy();
    $account = xBatchAccountWithToken();
    $first = xTargetFor($account, '500');
    $second = xTargetFor($account, '501');

    serveXReplySearch(new ArrayObject([
        ['id' => '901', 'conversation' => '500', 'at' => CarbonImmutable::now()->subMinutes(10)],
        ['id' => '902', 'conversation' => '500', 'at' => CarbonImmutable::now()->subMinutes(5)],
        ['id' => '903', 'conversation' => '501', 'at' => CarbonImmutable::now()->subMinutes(3)],
    ]));
    failInsertsWithDataError(PostTargetReply::class, 'remote_reply_id', '901');

    runAccountFetch($account);

    expect(PostTargetReply::withoutGlobalScopes()->pluck('remote_reply_id')->sort()->values()->all())->toBe(['902', '903']);
    expect($first->fresh()->reply_fetched_at)->not->toBeNull();
    expect($second->fresh()->reply_fetched_at)->not->toBeNull();
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $message === 'engagement.fetch.skipped'
        && $context['remote_reply_id'] === '901'
        && $context['sqlstate'] === '22001'
        && ! str_contains(json_encode($context, JSON_THROW_ON_ERROR), 'text of'));
});

test('a reply posted just before polling a post with no replies is fetched by the next poll', function () {
    $this->freezeSecond();
    $account = xBatchAccountWithToken();
    $account->forceFill(['token_expires_at' => now()->addMonth()])->save();
    $target = xTargetFor($account, '500');

    // Recent search ends 30 seconds before the request, so this one is not in the first answer.
    serveXReplySearch(new ArrayObject([
        ['id' => '901', 'conversation' => '500', 'at' => CarbonImmutable::now()->subSeconds(20)],
    ]));

    runAccountFetch($account);
    expect(PostTargetReply::withoutGlobalScopes()->count())->toBe(0);

    $this->travel(3)->days();
    runAccountFetch($account);

    expect(PostTargetReply::withoutGlobalScopes()->where('post_target_id', $target->id)->pluck('remote_reply_id')->all())->toBe(['901']);
});

test('a reply indexed after a newer one is fetched by the next poll, and the newer one is not announced again', function () {
    $this->freezeSecond();
    $account = xBatchAccountWithToken();
    $account->forceFill(['token_expires_at' => now()->addMonth()])->save();
    $target = xTargetFor($account, '500');

    serveXReplySearch(new ArrayObject([
        ['id' => '901', 'conversation' => '500', 'at' => CarbonImmutable::now()->subMinutes(6), 'visible' => CarbonImmutable::now()->addMinute()],
        ['id' => '902', 'conversation' => '500', 'at' => CarbonImmutable::now()->subMinutes(5)],
    ]));

    runAccountFetch($account);
    expect(PostTargetReply::withoutGlobalScopes()->pluck('remote_reply_id')->all())->toBe(['902']);

    $this->travel(3)->days();
    Event::fake([CommentReceived::class]);
    runAccountFetch($account);

    expect(PostTargetReply::withoutGlobalScopes()->where('post_target_id', $target->id)->pluck('remote_reply_id')->sort()->values()->all())->toBe(['901', '902']);
    Event::assertDispatchedTimes(CommentReceived::class, 1);
    Event::assertDispatched(CommentReceived::class, fn (CommentReceived $event): bool => $event->comment->remote_reply_id === '901');
});

test('the overlap never takes the search start_time out of the seven days X allows', function () {
    $this->freezeSecond();
    $account = xBatchAccountWithToken();
    $account->forceFill(['token_expires_at' => now()->addMonth()])->save();
    $target = xTargetFor($account, '500');
    $target->forceFill(['posted_at' => now()->subDays(8), 'reply_fetched_at' => now()->subDays(7)->addMinute()])->save();

    serveXReplySearch(new ArrayObject);
    runAccountFetch($account);

    Http::assertSent(function ($request): bool {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return CarbonImmutable::parse((string) $query['start_time'])->gt(CarbonImmutable::now()->subDays(7));
    });
});
