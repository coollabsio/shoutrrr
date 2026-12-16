<?php

// tests/Feature/Engagement/FetchPostTargetRepliesTest.php
use App\Dto\Engagement\FetchedReply;
use App\Dto\Engagement\ReplyFetchResult;
use App\Enums\Platform;
use App\Events\CommentReceived;
use App\Jobs\FetchPostTargetReplies;
use App\Models\ConnectedAccount;
use App\Models\ConnectedAccountSecret;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\PostTargetReply;
use App\Notifications\NewRepliesNotification;
use App\Services\Atproto\DPoP;
use App\Services\Billing\WorkspaceSubscriptionGate;
use App\Services\Engagement\Contracts\EngagementConnector;
use App\Services\Engagement\EngagementConnectorRegistry;
use App\Services\Engagement\ReplyPersister;
use App\Services\Publishing\TokenManager;
use App\Support\InstanceSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

function targetWithPost(): PostTarget
{
    $post = Post::factory()->create();

    // Give the account valid, non-expiring credentials so the real TokenManager
    // returns the stored token without making a live OAuth refresh call.
    $account = ConnectedAccount::factory()->create([
        'platform' => Platform::X->value,
        'token_expires_at' => now()->addHour(),
    ]);
    ConnectedAccountSecret::factory()->create([
        'connected_account_id' => $account->id,
        'access_token' => 'tok',
    ]);

    return PostTarget::factory()->for($post)->create([
        'connected_account_id' => $account->id,
        'platform' => Platform::Bluesky,
        'remote_id' => 'at://root',
        'remote_ids' => ['at://root'],
    ]);
}

function fakeFetch(array $replies): void
{
    $connector = Mockery::mock(EngagementConnector::class);
    $connector->shouldReceive('fetchReplies')->andReturn(ReplyFetchResult::ok($replies));

    $registry = Mockery::mock(EngagementConnectorRegistry::class);
    $registry->shouldReceive('for')->andReturn($connector);

    app()->instance(EngagementConnectorRegistry::class, $registry);
}

test('the job inserts fetched replies with the workspace id', function () {
    $target = targetWithPost();

    fakeFetch([
        new FetchedReply('at://r1', 'c1', 'at://root', 'fan', 'Fan', null, 'nice', CarbonImmutable::now()),
    ]);

    (new FetchPostTargetReplies($target))->handle(app(EngagementConnectorRegistry::class), app(TokenManager::class), app(ReplyPersister::class), app(InstanceSettings::class), app(WorkspaceSubscriptionGate::class));

    $reply = PostTargetReply::withoutGlobalScopes()->first();
    expect($reply->remote_reply_id)->toBe('at://r1');
    expect($reply->workspace_id)->toBe($target->post->workspace_id);
    expect($target->fresh()->reply_fetched_at)->not->toBeNull();
});

test('the job does not fetch replies for a disabled account', function () {
    $target = targetWithPost();
    $target->account->forceFill(['disabled_at' => now()])->save();

    $registry = Mockery::mock(EngagementConnectorRegistry::class);
    $registry->shouldNotReceive('for');

    (new FetchPostTargetReplies($target))->handle($registry, app(TokenManager::class), app(ReplyPersister::class), app(InstanceSettings::class), app(WorkspaceSubscriptionGate::class));

    expect($target->fresh()->reply_fetched_at)->toBeNull();
});

test('re-running the job does not duplicate replies', function () {
    $target = targetWithPost();
    $replies = [new FetchedReply('at://r1', 'c1', 'at://root', 'fan', 'Fan', null, 'nice', CarbonImmutable::now())];

    fakeFetch($replies);
    (new FetchPostTargetReplies($target))->handle(app(EngagementConnectorRegistry::class), app(TokenManager::class), app(ReplyPersister::class), app(InstanceSettings::class), app(WorkspaceSubscriptionGate::class));

    fakeFetch($replies);
    (new FetchPostTargetReplies($target))->handle(app(EngagementConnectorRegistry::class), app(TokenManager::class), app(ReplyPersister::class), app(InstanceSettings::class), app(WorkspaceSubscriptionGate::class));

    expect(PostTargetReply::withoutGlobalScopes()->count())->toBe(1);
});

test('the job resolves credentials for threads instead of passing an empty token', function () {
    // Regression: the reply-fetch job gated credential resolution to
    // X/Bluesky/LinkedIn, so Threads (and Facebook/Instagram) reached their
    // Graph connectors with `[]` and authenticated with an empty token.
    $post = Post::factory()->create();
    $account = ConnectedAccount::factory()->create([
        'platform' => Platform::Threads->value,
        'token_expires_at' => now()->addDays(30),
    ]);
    ConnectedAccountSecret::factory()->create([
        'connected_account_id' => $account->id,
        'access_token' => 'threads-token',
    ]);
    $target = PostTarget::factory()->for($post)->create([
        'connected_account_id' => $account->id,
        'platform' => Platform::Threads,
        'remote_id' => 'th-root',
        'remote_ids' => ['th-root'],
    ]);

    $captured = null;
    $connector = Mockery::mock(EngagementConnector::class);
    $connector->shouldReceive('fetchReplies')
        ->andReturnUsing(function ($account, $target, $credentials) use (&$captured) {
            $captured = $credentials;

            return ReplyFetchResult::ok([]);
        });
    $registry = Mockery::mock(EngagementConnectorRegistry::class);
    $registry->shouldReceive('for')->andReturn($connector);
    app()->instance(EngagementConnectorRegistry::class, $registry);

    (new FetchPostTargetReplies($target))->handle(app(EngagementConnectorRegistry::class), app(TokenManager::class), app(ReplyPersister::class), app(InstanceSettings::class), app(WorkspaceSubscriptionGate::class));

    expect($captured)->toBe(['access_token' => 'threads-token']);
});

test('an empty fetch increments the empty streak; a non-empty fetch resets it', function () {
    $target = targetWithPost();
    $target->forceFill(['reply_fetch_empty_streak' => 2])->save();

    fakeFetch([]);
    (new FetchPostTargetReplies($target))->handle(app(EngagementConnectorRegistry::class), app(TokenManager::class), app(ReplyPersister::class), app(InstanceSettings::class), app(WorkspaceSubscriptionGate::class));
    expect($target->fresh()->reply_fetch_empty_streak)->toBe(3);

    fakeFetch([
        new FetchedReply('at://r1', 'c1', 'at://root', 'fan', 'Fan', null, 'nice', CarbonImmutable::now()),
    ]);
    (new FetchPostTargetReplies($target->fresh()))->handle(app(EngagementConnectorRegistry::class), app(TokenManager::class), app(ReplyPersister::class), app(InstanceSettings::class), app(WorkspaceSubscriptionGate::class));
    expect($target->fresh()->reply_fetch_empty_streak)->toBe(0);
});

test('the fetch outcome is logged for fleet visibility', function () {
    Log::spy();
    $target = targetWithPost();

    fakeFetch([
        new FetchedReply('at://r1', 'c1', 'at://root', 'fan', 'Fan', null, 'nice', CarbonImmutable::now()),
    ]);

    (new FetchPostTargetReplies($target))->handle(app(EngagementConnectorRegistry::class), app(TokenManager::class), app(ReplyPersister::class), app(InstanceSettings::class), app(WorkspaceSubscriptionGate::class));

    Log::shouldHaveReceived('info')
        ->withArgs(fn (string $message, array $context): bool => $message === 'engagement.fetch'
            && $context['outcome'] === 'ok'
            && $context['inserted'] === 1)
        ->once();
});

test('a rate-limited fetch parks the account and does not stamp reply_fetched_at', function () {
    $this->freezeTime();
    $target = targetWithPost();

    $connector = Mockery::mock(EngagementConnector::class);
    $connector->shouldReceive('fetchReplies')->andReturn(ReplyFetchResult::rateLimited('slow down', 120));
    $registry = Mockery::mock(EngagementConnectorRegistry::class);
    $registry->shouldReceive('for')->andReturn($connector);
    app()->instance(EngagementConnectorRegistry::class, $registry);

    (new FetchPostTargetReplies($target))->handle(app(EngagementConnectorRegistry::class), app(TokenManager::class), app(ReplyPersister::class), app(InstanceSettings::class), app(WorkspaceSubscriptionGate::class));

    expect($target->fresh()->reply_fetched_at)->toBeNull();
    $account = $target->account()->withoutGlobalScopes()->first();
    expect($account->engagement_rate_limited_until->timestamp)->toBe(now()->addSeconds(120)->timestamp);
});

test('a failed fetch does not stamp reply_fetched_at', function () {
    $target = targetWithPost();

    $connector = Mockery::mock(EngagementConnector::class);
    $connector->shouldReceive('fetchReplies')->andReturn(ReplyFetchResult::failed('boom'));
    $registry = Mockery::mock(EngagementConnectorRegistry::class);
    $registry->shouldReceive('for')->andReturn($connector);
    app()->instance(EngagementConnectorRegistry::class, $registry);

    (new FetchPostTargetReplies($target))->handle(app(EngagementConnectorRegistry::class), app(TokenManager::class), app(ReplyPersister::class), app(InstanceSettings::class), app(WorkspaceSubscriptionGate::class));

    expect($target->fresh()->reply_fetched_at)->toBeNull();
});

test('the job stores the base conversation id when fetched replies are out of order', function (): void {
    $target = targetWithPost();

    fakeFetch([
        new FetchedReply('at://child', 'c2', 'at://base', 'fan', 'Fan', null, 'child', CarbonImmutable::now()),
        new FetchedReply('at://base', 'c1', 'at://root', 'fan', 'Fan', null, 'base', CarbonImmutable::now()->subMinute()),
    ]);

    (new FetchPostTargetReplies($target))->handle(app(EngagementConnectorRegistry::class), app(TokenManager::class), app(ReplyPersister::class), app(InstanceSettings::class), app(WorkspaceSubscriptionGate::class));

    $child = PostTargetReply::withoutGlobalScopes()->where('remote_reply_id', 'at://child')->firstOrFail();

    expect($child->conversation_remote_id)->toBe('at://base');
});

function linkedInTargetWithCapability(?bool $capable): PostTarget
{
    $post = Post::factory()->create();

    $account = ConnectedAccount::factory()->create([
        'platform' => Platform::LinkedIn,
        'token_expires_at' => now()->addHour(),
        'capabilities' => $capable === null ? null : ['linkedin_engagement' => $capable],
    ]);
    ConnectedAccountSecret::factory()->create([
        'connected_account_id' => $account->id,
        'access_token' => 'li-token',
    ]);

    return PostTarget::factory()->for($post)->create([
        'connected_account_id' => $account->id,
        'platform' => Platform::LinkedIn,
        'remote_id' => 'urn:li:share:1',
        'remote_ids' => ['urn:li:share:1'],
    ]);
}

test('linkedin reply fetch is skipped for an account without the engagement capability', function () {
    $target = linkedInTargetWithCapability(null);

    // The connector must never be reached — we know the call would 403.
    $registry = Mockery::mock(EngagementConnectorRegistry::class);
    $registry->shouldNotReceive('for');

    (new FetchPostTargetReplies($target))->handle($registry, app(TokenManager::class), app(ReplyPersister::class), app(InstanceSettings::class), app(WorkspaceSubscriptionGate::class));

    expect($target->fresh()->reply_fetched_at)->toBeNull();
});

test('a linkedin unsupported fetch disables the account engagement capability', function () {
    $target = linkedInTargetWithCapability(true);

    $connector = Mockery::mock(EngagementConnector::class);
    $connector->shouldReceive('fetchReplies')->andReturn(ReplyFetchResult::unsupported('no access'));
    $registry = Mockery::mock(EngagementConnectorRegistry::class);
    $registry->shouldReceive('for')->andReturn($connector);
    app()->instance(EngagementConnectorRegistry::class, $registry);

    (new FetchPostTargetReplies($target))->handle(app(EngagementConnectorRegistry::class), app(TokenManager::class), app(ReplyPersister::class), app(InstanceSettings::class), app(WorkspaceSubscriptionGate::class));

    expect($target->account->fresh()->capabilities['linkedin_engagement'])->toBeFalse();
});

test('bluesky reply fetch does not refresh the single-use oauth token', function () {
    // Regression: Bluesky replies come from the public AppView, but the job still
    // refreshed the token every poll; each refresh rotates the single-use refresh
    // token and is one more chance for a replay that revokes the whole session.
    Http::fake();
    $post = Post::factory()->create();
    $account = ConnectedAccount::factory()->create([
        'platform' => Platform::Bluesky->value,
        'auth_method' => 'oauth',
        'token_expires_at' => now()->subMinute(),
    ]);
    ConnectedAccountSecret::factory()->create([
        'connected_account_id' => $account->id,
        'access_token' => 'old-access',
        'refresh_token' => 'old-refresh',
        'session' => [
            'token_endpoint' => 'https://auth.example/oauth/token',
            'client_id' => 'https://app.example/oauth/bluesky/client-metadata.json',
            'dpop_private_jwk' => app(DPoP::class)->generateKey(),
        ],
    ]);
    $target = PostTarget::factory()->for($post)->create([
        'connected_account_id' => $account->id,
        'platform' => Platform::Bluesky,
        'remote_id' => 'at://root',
        'remote_ids' => ['at://root'],
    ]);
    fakeFetch([]);

    (new FetchPostTargetReplies($target))->handle(app(EngagementConnectorRegistry::class), app(TokenManager::class), app(ReplyPersister::class), app(InstanceSettings::class), app(WorkspaceSubscriptionGate::class));

    Http::assertNothingSent();
    expect($account->secret->refresh()->refresh_token)->toBe('old-refresh');
});

test('a bluesky reply import that fails part way leaves the next poll able to fetch what it missed', function () {
    $this->freezeSecond();
    $post = Post::factory()->create();
    $account = ConnectedAccount::factory()->bluesky()->create(['remote_account_id' => 'did:owner']);
    $target = PostTarget::factory()->for($post)->create([
        'connected_account_id' => $account->id,
        'platform' => Platform::Bluesky,
        'remote_id' => 'at://did:owner/app.bsky.feed.post/root',
        'remote_ids' => ['at://did:owner/app.bsky.feed.post/root'],
    ]);

    $node = fn (string $rkey, CarbonImmutable $at): array => ['post' => [
        'uri' => "at://did:fan/app.bsky.feed.post/{$rkey}",
        'cid' => "cid-{$rkey}",
        'author' => ['did' => 'did:fan', 'handle' => 'fan.test'],
        'record' => ['text' => "text of {$rkey}", 'createdAt' => $at->toIso8601ZuluString()],
    ]];

    // The thread lists the newer reply first; the connector keeps only replies after `since`.
    Http::fake(['public.api.bsky.app/xrpc/app.bsky.feed.getPostThread*' => Http::response(['thread' => ['replies' => [
        $node('newer', CarbonImmutable::now()->subMinutes(5)),
        $node('older', CarbonImmutable::now()->subMinutes(10)),
    ]]])]);
    failNthInsert(PostTargetReply::class, 2);

    $fetch = fn () => (new FetchPostTargetReplies($target))->handle(app(EngagementConnectorRegistry::class), app(TokenManager::class), app(ReplyPersister::class), app(InstanceSettings::class), app(WorkspaceSubscriptionGate::class));

    expect($fetch)->toThrow(RuntimeException::class, 'insert 2 failed');
    expect(PostTargetReply::withoutGlobalScopes()->count())->toBe(1);

    $fetch();

    expect(PostTargetReply::withoutGlobalScopes()->pluck('remote_reply_id')->sort()->values()->all())->toBe([
        'at://did:fan/app.bsky.feed.post/newer',
        'at://did:fan/app.bsky.feed.post/older',
    ]);
});

test('a reply whose name, avatar, text or date do not fit their columns is stored made to fit', function () {
    $this->freezeSecond();
    $target = targetWithPost();

    fakeFetch([new FetchedReply(
        remoteReplyId: 'at://r1',
        remoteCid: 'c1',
        parentRemoteId: 'at://root',
        authorHandle: str_repeat('h', 300),
        authorName: 'Z'.str_repeat("\u{0301}", 300),
        authorAvatarUrl: 'https://cdn.example/'.str_repeat('a', 300),
        text: str_repeat('é', 40_000),
        remoteCreatedAt: CarbonImmutable::parse('2099-01-01T00:00:00Z'),
    )]);

    (new FetchPostTargetReplies($target))->handle(app(EngagementConnectorRegistry::class), app(TokenManager::class), app(ReplyPersister::class), app(InstanceSettings::class), app(WorkspaceSubscriptionGate::class));

    $reply = PostTargetReply::withoutGlobalScopes()->sole();
    expect(mb_strlen($reply->author_handle))->toBe(255);
    expect(mb_strlen((string) $reply->author_name))->toBe(255);
    expect($reply->author_avatar_url)->toBeNull();
    expect(strlen($reply->text))->toBeLessThanOrEqual(65_535);
    expect(mb_check_encoding($reply->text, 'UTF-8'))->toBeTrue();
    expect($reply->remote_created_at->toIso8601String())->toBe(now()->toIso8601String());
});

test('a bluesky reply dated before one already stored still arrives, and old ones are not announced again', function () {
    $this->freezeSecond();
    Notification::fake();
    $post = Post::factory()->create();
    $account = ConnectedAccount::factory()->bluesky()->create(['remote_account_id' => 'did:owner']);
    $target = PostTarget::factory()->for($post)->create([
        'connected_account_id' => $account->id,
        'platform' => Platform::Bluesky,
        'remote_id' => 'at://did:owner/app.bsky.feed.post/root',
        'remote_ids' => ['at://did:owner/app.bsky.feed.post/root'],
    ]);

    $node = fn (string $rkey, CarbonImmutable $at): array => ['post' => [
        'uri' => "at://did:fan/app.bsky.feed.post/{$rkey}",
        'cid' => "cid-{$rkey}",
        'author' => ['did' => 'did:fan', 'handle' => 'fan.test'],
        'record' => ['text' => "text of {$rkey}", 'createdAt' => $at->toIso8601ZuluString()],
    ]];
    $fetch = fn () => (new FetchPostTargetReplies($target))->handle(app(EngagementConnectorRegistry::class), app(TokenManager::class), app(ReplyPersister::class), app(InstanceSettings::class), app(WorkspaceSubscriptionGate::class));

    $thread = [$node('first', CarbonImmutable::now()->subMinute())];
    Http::fake(['public.api.bsky.app/xrpc/app.bsky.feed.getPostThread*' => function () use (&$thread) {
        return Http::response(['thread' => ['replies' => $thread]]);
    }]);
    $fetch();

    // createdAt is set by the replier's device; this one's clock runs slow.
    $thread[] = $node('slow-clock', CarbonImmutable::now()->subMinutes(10));
    Event::fake([CommentReceived::class]);
    $fetch();

    expect(PostTargetReply::withoutGlobalScopes()->pluck('remote_reply_id')->sort()->values()->all())->toBe([
        'at://did:fan/app.bsky.feed.post/first',
        'at://did:fan/app.bsky.feed.post/slow-clock',
    ]);
    Event::assertDispatchedTimes(CommentReceived::class, 1);
    Event::assertDispatched(CommentReceived::class, fn (CommentReceived $event): bool => $event->comment->remote_reply_id === 'at://did:fan/app.bsky.feed.post/slow-clock');
    Notification::assertSentTimes(NewRepliesNotification::class, 2);
});

function fetchTargetReplies(PostTarget $target): void
{
    (new FetchPostTargetReplies($target))->handle(app(EngagementConnectorRegistry::class), app(TokenManager::class), app(ReplyPersister::class), app(InstanceSettings::class), app(WorkspaceSubscriptionGate::class));
}

function fanReply(string $id, CarbonImmutable $at, string $text = 'nice', ?string $parent = 'at://root'): FetchedReply
{
    return new FetchedReply($id, 'c1', $parent, 'fan', 'Fan', null, $text, $at);
}

test('a reply dated in the future is stored at the fetch time and keeps that date on later polls', function () {
    $this->freezeSecond();
    $target = targetWithPost();
    $firstFetch = CarbonImmutable::now();

    // createdAt is set by the replier's device. 2030 fits every timestamp column.
    fakeFetch([fanReply('at://r1', CarbonImmutable::parse('2030-01-01T00:00:00Z'))]);
    fetchTargetReplies($target);
    expect(PostTargetReply::withoutGlobalScopes()->sole()->remote_created_at->toIso8601String())->toBe($firstFetch->toIso8601String());

    $this->travel(1)->hour();
    fakeFetch([fanReply('at://r1', CarbonImmutable::parse('2030-01-01T00:00:00Z'))]);
    fetchTargetReplies($target);

    expect(PostTargetReply::withoutGlobalScopes()->sole()->remote_created_at->toIso8601String())->toBe($firstFetch->toIso8601String());
});

test('a poll that finds nothing new writes no reply, and an edited reply is the only one written', function () {
    $this->freezeSecond();
    $target = targetWithPost();
    $replies = fn (string $editedText): array => [
        fanReply('at://r1', CarbonImmutable::now()->subMinutes(3), $editedText),
        fanReply('at://r2', CarbonImmutable::now()->subMinutes(2)),
        fanReply('at://r3', CarbonImmutable::now()->subMinute()),
    ];
    fakeFetch($replies('first words'));
    fetchTargetReplies($target);

    $replyQueries = [];
    DB::listen(function (QueryExecuted $query) use (&$replyQueries): void {
        if (str_contains($query->sql, 'post_target_replies')) {
            $replyQueries[] = strtok($query->sql, ' ');
        }
    });

    $this->travel(1)->hour();
    fakeFetch($replies('first words'));
    fetchTargetReplies($target);
    $unchanged = $replyQueries;

    $replyQueries = [];
    fakeFetch($replies('edited words'));
    fetchTargetReplies($target);

    expect(array_count_values($unchanged))->not->toHaveKeys(['update', 'insert'])
        ->and(array_count_values($replyQueries)['update'] ?? 0)->toBe(1)
        ->and(PostTargetReply::withoutGlobalScopes()->where('remote_reply_id', 'at://r1')->value('text'))->toBe('edited words');
    // The job's since, one read of the stored replies, the threading pass: not one per reply.
    expect(array_count_values($unchanged)['select'] ?? 0)->toBe(3);
});

test('a poll reads back only the stored replies it fetched, not the whole thread', function () {
    $target = targetWithPost();
    fakeFetch([
        fanReply('at://r1', CarbonImmutable::now()->subMinutes(3)),
        fanReply('at://r2', CarbonImmutable::now()->subMinutes(2)),
        fanReply('at://r3', CarbonImmutable::now()->subMinute()),
    ]);
    fetchTargetReplies($target);

    $fullRowsRead = 0;
    $counting = false;
    DB::listen(function (QueryExecuted $query) use (&$fullRowsRead, &$counting): void {
        if ($counting || ! str_starts_with(str_replace(['"', '`'], '', $query->sql), 'select * from post_target_replies')) {
            return;
        }

        $counting = true;
        $fullRowsRead += count(DB::select($query->sql, $query->bindings));
        $counting = false;
    });

    $this->travel(1)->hour();
    fakeFetch([fanReply('at://r3', CarbonImmutable::now()->subMinutes(61))]);
    fetchTargetReplies($target);

    expect($fullRowsRead)->toBe(1);
});

test('a refused update of a stored reply is skipped and the rest still arrive', function () {
    Log::spy();
    $target = targetWithPost();

    fakeFetch([fanReply('at://r1', CarbonImmutable::now()->subMinutes(5))]);
    fetchTargetReplies($target);

    // The platform now names a parent id longer than its column.
    fakeFetch([
        fanReply('at://r1', CarbonImmutable::now()->subMinutes(5), 'edited', 'at://'.str_repeat('p', 300)),
        fanReply('at://r2', CarbonImmutable::now()->subMinute()),
    ]);
    fetchTargetReplies($target);

    expect(PostTargetReply::withoutGlobalScopes()->pluck('remote_reply_id')->sort()->values()->all())->toBe(['at://r1', 'at://r2'])
        ->and(PostTargetReply::withoutGlobalScopes()->where('remote_reply_id', 'at://r1')->value('text'))->toBe('nice')
        ->and($target->fresh()->reply_fetched_at)->not->toBeNull();
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $message === 'engagement.fetch.skipped'
        && $context['remote_reply_id'] === 'at://r1'
        && $context['sqlstate'] === '22001');
})->skip(fn (): bool => DB::getDriverName() === 'sqlite', 'SQLite enforces no column length and raises no SQLSTATE class 22 at all.');
