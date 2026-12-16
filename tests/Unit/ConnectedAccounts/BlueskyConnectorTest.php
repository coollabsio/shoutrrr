<?php

use App\Enums\Platform;
use App\Services\ConnectedAccounts\BlueskyConnector;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    fakeDns([
        'bsky.social' => ['18.218.53.40'],
        'pds.example' => ['93.184.216.34'],
        'pds.example.com' => ['93.184.216.34'],
        'pds.host' => ['93.184.216.36'],
    ]);
});

function connector(): BlueskyConnector
{
    return new BlueskyConnector(app(HttpFactory::class));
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
    fakeDns(['pds.example' => [$address]]);

    expect(fn () => connector()->resolvePds('ada.example.com', 'https://pds.example'))
        ->toThrow(RuntimeException::class, 'That host resolves to a private or reserved address.');
})->with(['loopback' => '127.0.0.1', 'metadata' => '169.254.169.254', 'private' => '10.0.0.5']);

test('connect sends no credentials to a did document pds that resolves to an internal address', function () {
    fakeDns(['evil.example' => ['10.0.0.5']]);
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
    fakeDns(['evil.example' => ['127.0.0.1'], 'ada.evil.example' => ['169.254.169.254']]);
    Http::fake(['*' => Http::response([], 400)]);

    expect(connector()->resolveDid('ada.evil.example'))->toBeNull();

    Http::assertSent(fn ($request): bool => str_starts_with($request->url(), 'https://public.api.bsky.app/'));
    Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'evil.example/'));
});

test('requests to a user-chosen pds are pinned to the checked address, skip proxies and redirects', function () {
    fakeDns(['pds.example' => ['93.184.216.34']]);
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
            ->and($sent['allow_redirects'] ?? null)->toBeFalse();
    }
});
