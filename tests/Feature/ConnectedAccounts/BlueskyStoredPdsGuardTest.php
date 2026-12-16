<?php

declare(strict_types=1);

use App\Dto\Publishing\PublishContext;
use App\Enums\Platform;
use App\Models\ConnectedAccount;
use App\Models\ConnectedAccountSecret;
use App\Models\PostTarget;
use App\Models\PostTargetReply;
use App\Services\Atproto\DPoP;
use App\Services\ConnectedAccounts\BlueskyConnector;
use App\Services\Engagement\Connectors\BlueskyEngagementConnector;
use App\Services\Messaging\Connectors\BlueskyDirectMessageConnector;
use App\Services\Metrics\Connectors\BlueskyMetricsConnector;
use App\Services\Publishing\Connectors\BlueskyPublishConnector;
use App\Services\Publishing\TokenManager;
use Illuminate\Http\Client\Request;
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

beforeEach(function (): void {
    fakeDns(['pds.example' => ['10.0.0.5'], 'auth.example' => ['169.254.169.254']], othersPublic: true);
});

test('publishing does not reach a stored pds that now resolves to an internal address', function () {
    $sent = recordStoredPdsRequests();

    try {
        app(BlueskyPublishConnector::class)->publish(storedPdsPublishContext('https://pds.example'));
    } catch (RuntimeException) {
        // Refusing is the point; how the refusal surfaces is the job's concern.
    }

    expectNothingSentTo($sent, 'pds.example');
});

test('publishing to the stored pds is pinned to the checked address, bluesky hosts included', function (string $pds, string $pin) {
    fakeDns(['pds.example' => ['93.184.216.34'], 'bsky.social' => ['18.218.53.40']], othersPublic: true);
    $sent = recordStoredPdsRequests();

    $result = app(BlueskyPublishConnector::class)->publish(storedPdsPublishContext($pds));

    expect($result->isSuccessful())->toBeTrue();
    $toPds = array_values(array_filter($sent->getArrayCopy(), fn (array $entry): bool => str_starts_with($entry['url'], $pds.'/')));
    expect($toPds)->not->toBe([]);

    foreach ($toPds as $entry) {
        expect($entry['options']['curl'][CURLOPT_RESOLVE] ?? null)->toBe([$pin])
            ->and($entry['options']['proxy'] ?? null)->toBe('');
    }
})->with([
    'self-hosted' => ['https://pds.example', 'pds.example:443:93.184.216.34'],
    'bsky.social' => ['https://bsky.social', 'bsky.social:443:18.218.53.40'],
]);

test('liking a reply does not reach a stored pds that resolves internally', function () {
    $sent = recordStoredPdsRequests();
    $account = ConnectedAccount::factory()->bluesky()->create(['remote_account_id' => 'did:plc:me']);
    $reply = PostTargetReply::factory()->create(['remote_reply_id' => 'at://did:plc:fan/app.bsky.feed.post/xyz', 'remote_cid' => 'cidfan']);

    try {
        app(BlueskyEngagementConnector::class)->likeReply($account, $reply, ['session' => ['pds' => 'https://pds.example', 'accessJwt' => 'jwt']]);
    } catch (RuntimeException) {
    }

    expectNothingSentTo($sent, 'pds.example');
});

test('direct messages do not reach a stored pds that resolves internally', function () {
    $sent = recordStoredPdsRequests();
    $account = ConnectedAccount::factory()->bluesky()->create(['remote_account_id' => 'did:plc:me']);

    try {
        app(BlueskyDirectMessageConnector::class)->fetchConversations($account, ['session' => ['pds' => 'https://pds.example', 'accessJwt' => 'jwt']], null);
    } catch (RuntimeException) {
    }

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

    try {
        app(TokenManager::class)->fresh($account->fresh(), force: true);
    } catch (Throwable) {
    }

    expectNothingSentTo($sent, 'pds.example');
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

    try {
        app(TokenManager::class)->fresh($account->fresh(), force: true);
    } catch (Throwable) {
    }

    expectNothingSentTo($sent, 'auth.example');
});

test('bluesky appview requests pass the guard and are pinned', function () {
    fakeDns(['public.api.bsky.app' => ['18.218.53.41']], othersPublic: true);
    $sent = recordStoredPdsRequests();
    $account = ConnectedAccount::factory()->bluesky()->create(['remote_account_id' => 'did:plc:me']);

    app(BlueskyMetricsConnector::class)->fetchAccount($account, ['session' => ['pds' => 'https://bsky.social', 'accessJwt' => 'jwt']]);

    expect($sent)->not->toBeEmpty();
    foreach ($sent as $entry) {
        expect($entry['options']['curl'][CURLOPT_RESOLVE] ?? null)->toBe(['public.api.bsky.app:443:18.218.53.41']);
    }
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
