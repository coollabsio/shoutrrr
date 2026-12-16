<?php

use App\Enums\Platform;
use App\Services\ConnectedAccounts\BlueskyConnector;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    fakeDns([
        'bsky.social' => ['18.218.53.40'],
        'pds.example' => ['93.184.216.34'],
        'pds.example.com' => ['93.184.216.34'],
        'pds.host' => ['93.184.216.36'],
    ], othersPublic: true);
});

function connector(): BlueskyConnector
{
    return app(BlueskyConnector::class);
}

test('resolvePds uses a manual override verbatim, normalized', function () {
    expect(connector()->resolvePds('ada.example.com', 'https://pds.example.com/'))
        ->toBe('https://pds.example.com');
});

test('resolvePds rejects unsafe override URLs to prevent SSRF', function (string $override) {
    expect(fn () => connector()->resolvePds('ada.example.com', $override))
        ->toThrow(RuntimeException::class);
})->with([
    'plain http' => 'http://bsky.social',
    'localhost' => 'https://localhost',
    'loopback ip' => 'https://127.0.0.1',
    'link-local metadata' => 'https://169.254.169.254',
    'private range' => 'https://10.0.0.5',
    'internal tld' => 'https://pds.internal',
]);

test('resolvePds resolves the handle to its DID and PDS service endpoint', function () {
    Http::fake([
        '*xrpc/com.atproto.identity.resolveHandle*' => Http::response(['did' => 'did:plc:abc']),
        '*plc.directory/did:plc:abc' => Http::response([
            'service' => [
                ['id' => '#atproto_pds', 'type' => 'AtprotoPersonalDataServer', 'serviceEndpoint' => 'https://pds.host'],
            ],
        ]),
    ]);

    expect(connector()->resolvePds('ada.example.com', null))->toBe('https://pds.host');
});

test('resolvePds falls back to bsky.social when resolution fails', function () {
    Http::fake([
        '*xrpc/com.atproto.identity.resolveHandle*' => Http::response([], 400),
    ]);

    expect(connector()->resolvePds('nope.invalid', null))->toBe('https://bsky.social');
});

test('connect creates a session and returns a dto with the app password and session blob', function () {
    Http::fake([
        '*xrpc/com.atproto.server.createSession' => Http::response([
            'did' => 'did:plc:abc',
            'handle' => 'ada.bsky.social',
            'accessJwt' => 'access-jwt',
            'refreshJwt' => 'refresh-jwt',
        ]),
        '*xrpc/app.bsky.actor.getProfile*' => Http::response([
            'did' => 'did:plc:abc',
            'handle' => 'ada.bsky.social',
            'displayName' => 'Ada Lovelace',
            'avatar' => 'https://cdn.bsky/ada.jpg',
        ]),
    ]);

    $data = connector()->connect('ada.bsky.social', 'app-pass-1234', 'https://bsky.social');

    expect($data->platform)->toBe(Platform::Bluesky)
        ->and($data->remoteAccountId)->toBe('did:plc:abc')
        ->and($data->handle)->toBe('@ada.bsky.social')
        ->and($data->displayName)->toBe('Ada Lovelace')
        ->and($data->avatarUrl)->toBe('https://cdn.bsky/ada.jpg')
        ->and($data->authMethod)->toBe('app_password')
        ->and($data->appPassword)->toBe('app-pass-1234')
        ->and($data->session)->toMatchArray(['accessJwt' => 'access-jwt', 'refreshJwt' => 'refresh-jwt']);
});

test('a service url whose name resolves to an internal address is refused', function (string $address) {
    fakeDns(['pds.example' => [$address]], othersPublic: true);

    expect(fn () => connector()->resolvePds('ada.example.com', 'https://pds.example'))
        ->toThrow(RuntimeException::class, 'That host resolves to a private or reserved address.');
})->with(['loopback' => '127.0.0.1', 'metadata' => '169.254.169.254', 'private' => '10.0.0.5']);

test('connect sends no credentials to a did document pds that resolves to an internal address', function () {
    fakeDns(['evil.example' => ['10.0.0.5']], othersPublic: true);
    Http::fake([
        '*xrpc/com.atproto.identity.resolveHandle*' => Http::response(['did' => 'did:plc:abc']),
        '*plc.directory/did:plc:abc' => Http::response([
            'service' => [['type' => 'AtprotoPersonalDataServer', 'serviceEndpoint' => 'https://evil.example']],
        ]),
        '*' => Http::response(['did' => 'did:plc:abc', 'accessJwt' => 'jwt']),
    ]);

    expect(fn () => connector()->connect('ada.example.com', 'app-pass-1234'))
        ->toThrow(RuntimeException::class, 'That host resolves to a private or reserved address.');

    Http::assertNotSent(fn ($request): bool => str_starts_with($request->url(), 'https://evil.example'));
});

test('handle resolution skips handle domains that resolve to an internal address', function () {
    fakeDns(['evil.example' => ['127.0.0.1'], 'ada.evil.example' => ['169.254.169.254']], othersPublic: true);
    Http::fake(['*' => Http::response([], 400)]);

    expect(connector()->resolveDid('ada.evil.example'))->toBeNull();

    Http::assertSent(fn ($request): bool => str_starts_with($request->url(), 'https://public.api.bsky.app/'));
    Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'evil.example/'));
});

test('requests to a user-chosen pds are pinned to the checked address, skip proxies and cap redirects', function () {
    fakeDns(['pds.example' => ['93.184.216.34']], othersPublic: true);
    $options = [];
    Http::fake(function ($request, array $sent) use (&$options) {
        $options[$request->url()] = $sent;

        return Http::response([
            'did' => 'did:plc:abc',
            'handle' => 'ada.example.com',
            'accessJwt' => 'access-jwt',
            'refreshJwt' => 'refresh-jwt',
        ]);
    });

    connector()->connect('did:plc:abc', 'app-pass-1234', 'https://pds.example');

    $pdsRequests = array_filter($options, fn (string $url): bool => str_starts_with($url, 'https://pds.example/'), ARRAY_FILTER_USE_KEY);

    expect($pdsRequests)->toHaveCount(2);

    foreach ($pdsRequests as $sent) {
        expect($sent['curl'][CURLOPT_RESOLVE] ?? null)->toBe(['pds.example:443:93.184.216.34'])
            ->and($sent['proxy'] ?? null)->toBe('')
            ->and($sent['allow_redirects']['max'] ?? null)->toBe(3);
    }
});

test('handle resolution follows a redirect to a public host, pinned to its checked address', function () {
    fakeDns(['example.com' => ['93.184.216.34'], 'moved.example' => ['93.184.216.40']], othersPublic: true);
    $sent = [];
    Http::fake(function ($request, array $options) use (&$sent) {
        $sent[$request->url()] = $options['curl'] ?? null;

        return match (true) {
            str_starts_with($request->url(), 'https://example.com/') => Http::response('', 302, ['Location' => 'https://moved.example/resolve']),
            $request->url() === 'https://moved.example/resolve' => Http::response(['did' => 'did:plc:moved']),
            default => Http::response([], 400),
        };
    });

    expect(connector()->resolveDid('ada.example.com'))->toBe('did:plc:moved')
        ->and($sent['https://moved.example/resolve'])->toBe([CURLOPT_RESOLVE => ['moved.example:443:93.184.216.40']]);
});

test('handle resolution refuses a redirect to an internal, plain-http or too-distant target', function (string $location, array $dns) {
    fakeDns(['example.com' => ['93.184.216.34'], 'ada.example.com' => ['93.184.216.35'], ...$dns], othersPublic: true);
    Http::fake(function ($request) use ($location) {
        return match (true) {
            str_starts_with($request->url(), 'https://example.com/'), str_starts_with($request->url(), 'https://ada.example.com/') => Http::response('', 302, ['Location' => $location]),
            str_starts_with($request->url(), 'https://hop') => Http::response('', 307, ['Location' => 'https://hop'.((int) substr((string) parse_url($request->url(), PHP_URL_HOST), 3) + 1).'.example/']),
            str_starts_with($request->url(), 'https://public.api.bsky.app/') => Http::response([], 400),
            default => Http::response(['did' => 'did:plc:reached']),
        };
    });

    expect(connector()->resolveDid('ada.example.com'))->toBeNull();
})->with([
    'name resolving to a private address' => ['https://inside.example/resolve', ['inside.example' => ['10.0.0.5']]],
    'metadata ip literal' => ['https://169.254.169.254/latest', []],
    'plain http' => ['http://moved.example/resolve', ['moved.example' => ['93.184.216.40']]],
    'more than three hops' => ['https://hop1.example/', ['hop1.example' => ['93.184.216.41'], 'hop2.example' => ['93.184.216.42'], 'hop3.example' => ['93.184.216.43'], 'hop4.example' => ['93.184.216.44'], 'hop5.example' => ['93.184.216.45']]],
]);

test('connect sends the session token only while the profile request stays on the pds', function () {
    fakeDns(['pds.example' => ['93.184.216.34'], 'cdn.example' => ['93.184.216.50']], othersPublic: true);
    Http::fake(function ($request) {
        return match (true) {
            str_ends_with($request->url(), '/xrpc/com.atproto.server.createSession') => Http::response(['did' => 'did:plc:abc', 'handle' => 'ada.example.com', 'accessJwt' => 'access-jwt', 'refreshJwt' => 'r']),
            str_starts_with($request->url(), 'https://pds.example/xrpc/app.bsky.actor.getProfile') => Http::response('', 302, ['Location' => 'https://cdn.example/profile']),
            $request->url() === 'https://cdn.example/profile' => Http::response(['handle' => 'ada.example.com', 'displayName' => 'Ada']),
            default => Http::response([], 400),
        };
    });

    $data = connector()->connect('did:plc:abc', 'app-pass-1234', 'https://pds.example');

    expect($data->displayName)->toBe('Ada');
    Http::assertSent(fn ($request): bool => str_starts_with($request->url(), 'https://pds.example/xrpc/app.bsky.actor.getProfile') && $request->hasHeader('Authorization'));
    Http::assertSent(fn ($request): bool => $request->url() === 'https://cdn.example/profile' && ! $request->hasHeader('Authorization'));
});
