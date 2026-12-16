<?php

declare(strict_types=1);

use App\Dto\Publishing\PublishContext;
use App\Enums\ConnectedAccountStatus;
use App\Enums\EngagementStatus;
use App\Enums\Platform;
use App\Exceptions\TokenRefreshException;
use App\Exceptions\TransientTokenRefreshException;
use App\Jobs\FetchAccountMessages;
use App\Models\ConnectedAccount;
use App\Models\ConnectedAccountSecret;
use App\Models\Conversation;
use App\Models\PostTarget;
use App\Models\PostTargetReply;
use App\Services\Atproto\AtprotoHttp;
use App\Services\Atproto\DPoP;
use App\Services\ConnectedAccounts\BlueskyConnector;
use App\Services\Engagement\Connectors\BlueskyEngagementConnector;
use App\Services\Messaging\Connectors\BlueskyDirectMessageConnector;
use App\Services\Messaging\MessageActions;
use App\Services\Publishing\Connectors\BlueskyPublishConnector;
use App\Services\Publishing\TokenManager;
use App\Support\RefusedHostException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Http;

/**
 * Every request the fake receives, with the options it was sent with.
 *
 * @return ArrayObject<int, array{url: string, options: array<string, mixed>}>
 */
function recordStoredPdsRequests(): ArrayObject
{
    $sent = new ArrayObject;

    Http::fake(function (Request $request, array $options) use ($sent) {
        $sent[] = ['url' => $request->url(), 'options' => $options];

        return Http::response(['uri' => 'at://did:plc:me/app.bsky.feed.post/1', 'cid' => 'cid1', 'convos' => [], 'posts' => []]);
    });

    return $sent;
}

function storedPdsPublishContext(string $pds): PublishContext
{
    return new PublishContext(
        target: PostTarget::factory()->create(['platform' => Platform::Bluesky->value]),
        segments: ['hello'],
        media: [],
        account: ConnectedAccount::factory()->bluesky()->create(['remote_account_id' => 'did:plc:me']),
        credentials: ['session' => ['accessJwt' => 'jwt', 'pds' => $pds]],
    );
}

/**
 * @param  ArrayObject<int, array{url: string, options: array<string, mixed>}>  $sent
 */
function expectNothingSentTo(ArrayObject $sent, string $host): void
{
    expect(array_filter($sent->getArrayCopy(), fn (array $entry): bool => parse_url($entry['url'], PHP_URL_HOST) === $host))->toBe([]);
}

/**
 * The account was flipped to needs-attention, with a reason that says why and how to allow it.
 */
function expectRefusedBlueskyServer(ConnectedAccount $account): void
{
    $account->refresh();

    expect($account->status)->toBe(ConnectedAccountStatus::NeedsAttention)
        ->and($account->refresh_failure_reason)->toBe("Your Bluesky server's address isn't reachable from this app. Reconnect, or ask the person who runs this app.");
}

/**
 * Have the account's server refused once (a quiet, transient failure), then
 * move the clock past the 24 hours a refusal must last before the account is
 * flipped.
 */
function refuseBlueskyServerForADay(ConnectedAccount $account): void
{
    expect(fn () => app(TokenManager::class)->fresh($account->fresh()))->toThrow(TransientTokenRefreshException::class);
    expect($account->fresh()->status)->toBe(ConnectedAccountStatus::Active);

    test()->travel(24)->hours();
    test()->travel(1)->minutes();
}

/**
 * A Bluesky app-password account with DM consent whose stored PDS is $pds and whose session is still valid.
 */
function blueskyAccountOnPds(string $pds): ConnectedAccount
{
    $account = ConnectedAccount::factory()->bluesky()->create([
        'remote_account_id' => 'did:plc:me',
        'capabilities' => ['dm_enabled' => true],
    ]);
    ConnectedAccountSecret::factory()->create([
        'connected_account_id' => $account->id,
        'app_password' => null,
        'session' => ['accessJwt' => 'jwt', 'pds' => $pds],
    ]);

    return $account->fresh();
}

beforeEach(function (): void {
    fakeDns(['pds.example' => ['10.0.0.5'], 'auth.example' => ['169.254.169.254']], othersPublic: true);
});

test('publishing does not reach a stored pds that now resolves to an internal address', function () {
    $sent = recordStoredPdsRequests();

    expect(fn () => app(BlueskyPublishConnector::class)->publish(storedPdsPublishContext('https://pds.example')))
        ->toThrow(RefusedHostException::class, 'That host resolves to a private or reserved address.');

    expectNothingSentTo($sent, 'pds.example');
});

test('publishing to a self-hosted pds is pinned to the checked address, with no proxy and no compression', function () {
    fakeDns(['pds.example' => ['93.184.216.34']], othersPublic: true);
    $sent = recordStoredPdsRequests();

    $result = withEnvironmentProxy('http://proxy.test:3128', fn () => app(BlueskyPublishConnector::class)->publish(storedPdsPublishContext('https://pds.example')));

    expect($result->isSuccessful())->toBeTrue();
    $toPds = array_values(array_filter($sent->getArrayCopy(), fn (array $entry): bool => str_starts_with($entry['url'], 'https://pds.example/')));
    expect($toPds)->not->toBe([]);

    foreach ($toPds as $entry) {
        expect($entry['options']['curl'][CURLOPT_RESOLVE] ?? null)->toBe(['pds.example:443:93.184.216.34'])
            ->and($entry['options']['proxy'] ?? null)->toBe('')
            ->and($entry['options']['decode_content'] ?? null)->toBeFalse();
    }
});

test('requests to bluesky\'s own hosts use the environment proxy and normal compression, without a pin', function (string $url) {
    fakeDns([]);
    $sent = recordStoredPdsRequests();

    withEnvironmentProxy('http://proxy.test:3128', fn () => app(AtprotoHttp::class)->get($url));

    expect($sent)->toHaveCount(1)
        ->and($sent[0]['options']['curl'][CURLOPT_RESOLVE] ?? null)->toBeNull()
        ->and($sent[0]['options']['proxy'] ?? null)->toMatchArray(['https' => 'http://proxy.test:3128'])
        ->and($sent[0]['options']['decode_content'] ?? true)->not->toBeFalse();
})->with([
    'https://bsky.social/xrpc/com.atproto.server.describeServer',
    'https://BSKY.SOCIAL/xrpc/com.atproto.server.describeServer',
    'https://morel.us-east.host.bsky.network/xrpc/com.atproto.repo.getRecord',
    'https://public.api.bsky.app/xrpc/app.bsky.actor.getProfile',
    'https://video.bsky.app/xrpc/app.bsky.video.getJobStatus',
    'https://api.bsky.chat/xrpc/chat.bsky.convo.listConvos',
    'https://plc.directory/did:plc:me',
]);

test('a lookalike of a bluesky host is still checked and refused', function (string $url) {
    fakeDns([parse_url($url, PHP_URL_HOST) => ['10.0.0.5']]);
    $sent = recordStoredPdsRequests();

    expect(fn () => app(AtprotoHttp::class)->get($url))
        ->toThrow(RefusedHostException::class, 'private or reserved address');
    expect($sent)->toBeEmpty();
})->with([
    'https://evilbsky.social/xrpc/x',
    'https://bsky.social.evil.example/xrpc/x',
    'https://evil-bsky.network/xrpc/x',
    'https://bsky.app.evil.example/xrpc/x',
    'https://plc.directory.evil.example/did:plc:me',
    'https://notapi.bsky.chat.evil.example/xrpc/x',
]);

test('bluesky\'s own hosts still require https', function () {
    expect(fn () => app(AtprotoHttp::class)->get('http://bsky.social/xrpc/x'))
        ->toThrow(RefusedHostException::class, 'must use https');
});

test('liking a reply does not reach a stored pds that resolves internally', function () {
    $sent = recordStoredPdsRequests();
    $account = ConnectedAccount::factory()->bluesky()->create(['remote_account_id' => 'did:plc:me']);
    $reply = PostTargetReply::factory()->create(['remote_reply_id' => 'at://did:plc:fan/app.bsky.feed.post/xyz', 'remote_cid' => 'cidfan']);

    expect(fn () => app(BlueskyEngagementConnector::class)->likeReply($account, $reply, ['session' => ['pds' => 'https://pds.example', 'accessJwt' => 'jwt']]))
        ->toThrow(RefusedHostException::class, 'That host resolves to a private or reserved address.');

    expectNothingSentTo($sent, 'pds.example');
});

test('direct messages do not reach a stored pds that resolves internally', function () {
    $sent = recordStoredPdsRequests();
    $account = ConnectedAccount::factory()->bluesky()->create(['remote_account_id' => 'did:plc:me']);

    expect(fn () => app(BlueskyDirectMessageConnector::class)->fetchConversations($account, ['session' => ['pds' => 'https://pds.example', 'accessJwt' => 'jwt']], null))
        ->toThrow(RefusedHostException::class, 'That host resolves to a private or reserved address.');

    expectNothingSentTo($sent, 'pds.example');
});

test('an app-password refresh does not send the session to a stored pds that resolves internally', function () {
    $sent = recordStoredPdsRequests();
    $account = ConnectedAccount::factory()->bluesky()->create(['token_expires_at' => null, 'remote_account_id' => 'did:plc:me']);
    ConnectedAccountSecret::factory()->create([
        'connected_account_id' => $account->id,
        'app_password' => 'app-pass',
        'session' => ['accessJwt' => 'stale', 'refreshJwt' => 'rjwt', 'pds' => 'https://pds.example'],
    ]);
    refuseBlueskyServerForADay($account);

    expect(fn () => app(TokenManager::class)->fresh($account->fresh(), force: true))
        ->toThrow(TokenRefreshException::class);

    expectNothingSentTo($sent, 'pds.example');
    expectRefusedBlueskyServer($account);
});

test('an oauth refresh does not post the refresh token to a stored endpoint that resolves internally', function () {
    $sent = recordStoredPdsRequests();
    $account = ConnectedAccount::factory()->create([
        'platform' => Platform::Bluesky->value,
        'auth_method' => 'oauth',
        'token_expires_at' => now()->subMinute(),
    ]);
    ConnectedAccountSecret::factory()->create([
        'connected_account_id' => $account->id,
        'access_token' => 'access',
        'refresh_token' => 'refresh',
        'session' => [
            'pds' => 'https://bsky.social',
            'token_endpoint' => 'https://auth.example/oauth/token',
            'client_id' => 'http://localhost/?redirect_uri=http%3A%2F%2F127.0.0.1%2Fcallback',
            'dpop_private_jwk' => app(DPoP::class)->generateKey(),
        ],
    ]);
    refuseBlueskyServerForADay($account);

    expect(fn () => app(TokenManager::class)->fresh($account->fresh(), force: true))
        ->toThrow(TokenRefreshException::class);

    expectNothingSentTo($sent, 'auth.example');
    expectRefusedBlueskyServer($account);
});

test('a first refusal fails quietly as transient and leaves the account active', function () {
    $sent = recordStoredPdsRequests();
    $account = blueskyAccountOnPds('https://pds.example');

    expect(fn () => app(TokenManager::class)->fresh($account))->toThrow(TransientTokenRefreshException::class);
    FetchAccountMessages::dispatchSync($account->fresh());

    test()->travel(23)->hours();
    expect(fn () => app(TokenManager::class)->fresh($account->fresh()))->toThrow(TransientTokenRefreshException::class);

    expect($sent)->toBeEmpty()
        ->and($account->refresh()->status)->toBe(ConnectedAccountStatus::Active)
        ->and($account->refresh_failure_reason)->toBeNull();
});

test('a passing check in between starts the 24 hours again', function () {
    $account = blueskyAccountOnPds('https://pds.example');
    $account->forceFill(['last_refreshed_at' => now()])->save();

    expect(fn () => app(TokenManager::class)->fresh($account->fresh()))->toThrow(TransientTokenRefreshException::class);

    test()->travel(12)->hours();
    $account->forceFill(['last_refreshed_at' => now()])->save();
    fakeDns(['pds.example' => ['93.184.216.34']]);
    app(TokenManager::class)->fresh($account->fresh());

    test()->travel(13)->hours();
    $account->forceFill(['last_refreshed_at' => now()])->save();
    fakeDns(['pds.example' => ['10.0.0.5']]);

    expect(fn () => app(TokenManager::class)->fresh($account->fresh()))->toThrow(TransientTokenRefreshException::class);
    expect($account->refresh()->status)->toBe(ConnectedAccountStatus::Active);
});

test('a self-hoster can allow a pds on a private address', function () {
    config(['services.bluesky.allow_private_networks' => true]);
    $sent = recordStoredPdsRequests();

    $result = app(BlueskyPublishConnector::class)->publish(storedPdsPublishContext('https://pds.example'));

    expect($result->isSuccessful())->toBeTrue();
    $toPds = array_values(array_filter($sent->getArrayCopy(), fn (array $entry): bool => str_starts_with($entry['url'], 'https://pds.example/')));
    expect($toPds)->not->toBe([])
        ->and($toPds[0]['options']['curl'][CURLOPT_RESOLVE] ?? null)->toBe(['pds.example:443:10.0.0.5']);
});

test('allowing private networks still requires https', function () {
    config(['services.bluesky.allow_private_networks' => true]);

    expect(fn () => app(BlueskyConnector::class)->resolvePds('ada.example.com', 'http://pds.example'))
        ->toThrow(RuntimeException::class, 'must use https');
    expect(fn () => app(BlueskyConnector::class)->resolvePds('ada.example.com', 'https://pds.example'))
        ->not->toThrow(RuntimeException::class);
});

test('a still-valid session is refused too, before any request', function () {
    $sent = recordStoredPdsRequests();
    $account = blueskyAccountOnPds('https://pds.example');
    refuseBlueskyServerForADay($account);

    expect(fn () => app(TokenManager::class)->fresh($account))->toThrow(TokenRefreshException::class);

    expect($sent)->toBeEmpty();
    expectRefusedBlueskyServer($account);
});

test('a pds that does not resolve is a transient problem and does not flip the account', function () {
    fakeDns([]);
    $sent = recordStoredPdsRequests();
    $account = ConnectedAccount::factory()->bluesky()->create(['token_expires_at' => null, 'remote_account_id' => 'did:plc:me']);
    ConnectedAccountSecret::factory()->create([
        'connected_account_id' => $account->id,
        'app_password' => 'app-pass',
        'session' => ['accessJwt' => 'stale', 'refreshJwt' => 'rjwt', 'pds' => 'https://pds.example'],
    ]);

    expect(fn () => app(TokenManager::class)->fresh($account->fresh(), force: true))
        ->toThrow(TransientTokenRefreshException::class);

    expect($sent)->toBeEmpty()
        ->and($account->refresh()->status)->toBe(ConnectedAccountStatus::Active);
});

test('a pds that resolves to a sinkhole is a transient problem and does not flip the account', function (string $sinkhole) {
    fakeDns(['pds.example' => [$sinkhole]]);
    $sent = recordStoredPdsRequests();
    $account = blueskyAccountOnPds('https://pds.example');
    $account->forceFill(['last_refreshed_at' => now()])->save();

    expect(fn () => app(TokenManager::class)->fresh($account))->not->toThrow(TokenRefreshException::class);

    expectNothingSentTo($sent, 'pds.example');
    expect($account->refresh()->status)->toBe(ConnectedAccountStatus::Active);
})->with(['0.0.0.0', '::']);

test('sending a dm from the ui gets the usual reconnect answer, not an error', function () {
    $account = blueskyAccountOnPds('https://pds.example');
    refuseBlueskyServerForADay($account);
    Context::add('workspace_id', $account->workspace_id);
    $conversation = Conversation::factory()->for($account, 'account')->create([
        'workspace_id' => $account->workspace_id,
        'platform' => Platform::Bluesky,
    ]);
    $sent = recordStoredPdsRequests();

    $result = app(MessageActions::class)->send($conversation, 'hello', []);

    expect($result->status)->toBe(EngagementStatus::AuthExpired)
        ->and($sent)->toBeEmpty();
    expectRefusedBlueskyServer($account);
});

test('the dm poller stops quietly for a refused pds', function () {
    $account = blueskyAccountOnPds('https://pds.example');
    refuseBlueskyServerForADay($account);
    $sent = recordStoredPdsRequests();

    FetchAccountMessages::dispatchSync($account);

    expect($sent)->toBeEmpty();
    expectRefusedBlueskyServer($account);
});

test('a bluesky request that is not a read does not follow a redirect', function (int $status, string $method) {
    $sent = new ArrayObject;
    Http::fake(function (Request $request) use ($sent, $status) {
        $sent[] = $request->method().' '.$request->url();

        return str_starts_with($request->url(), 'https://pds.public.example/')
            ? Http::response('', $status, ['Location' => 'https://elsewhere.example/xrpc/com.atproto.server.createSession'])
            : Http::response(['ok' => true]);
    });

    $response = app(AtprotoHttp::class)->{$method}('https://pds.public.example/xrpc/com.atproto.server.createSession', ['identifier' => 'me']);

    expect($response->status())->toBe($status)
        ->and($sent->getArrayCopy())->toBe([strtoupper($method).' https://pds.public.example/xrpc/com.atproto.server.createSession']);
})->with([
    'post 307' => [307, 'post'],
    'post 302' => [302, 'post'],
    'put 308' => [308, 'put'],
    'delete 301' => [301, 'delete'],
]);

test('a bluesky read still follows a redirect', function () {
    $sent = new ArrayObject;
    Http::fake(function (Request $request) use ($sent) {
        $sent[] = $request->url();

        return str_starts_with($request->url(), 'https://pds.public.example/')
            ? Http::response('', 302, ['Location' => 'https://elsewhere.example/xrpc/app.bsky.actor.getProfile'])
            : Http::response(['ok' => true]);
    });

    $response = app(AtprotoHttp::class)->get('https://pds.public.example/xrpc/app.bsky.actor.getProfile');

    expect($response->json('ok'))->toBeTrue()
        ->and($sent->getArrayCopy())->toBe([
            'https://pds.public.example/xrpc/app.bsky.actor.getProfile',
            'https://elsewhere.example/xrpc/app.bsky.actor.getProfile',
        ]);
});
