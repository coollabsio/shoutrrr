<?php

declare(strict_types=1);

use App\Support\PublicUrlGuard;
use App\Support\RefusedHostException;
use App\Support\SafeImageFetcher;
use App\Support\SafeVideoFetcher;
use App\Support\UnresolvableHostException;
use Illuminate\Http\Client\Factory as HttpFactory;

test('public addresses pass', fn (string $ip) => expect(app(PublicUrlGuard::class)->isPublic($ip))->toBeTrue())
    ->with(['8.8.8.8', '2606:4700::1111']);

test('non-public addresses are refused', fn (string $ip) => expect(app(PublicUrlGuard::class)->isPublic($ip))->toBeFalse())
    ->with([
        '127.0.0.1', '10.0.0.1', '169.254.169.254', '100.64.0.1', '198.18.0.1', '0.0.0.0', '224.0.0.1',
        '::1', 'fd00::1', 'fe80::1', 'ff02::1', '::ffff:10.0.0.1', '64:ff9b::a00:1', '2002:a00:1::',
        'fec0::1', '::7f00:1', '::a9fe:a9fe', '3fff::1', '5f00::1', '100:0:0:1::1', '4000::1',
    ]);

test('odd spellings of internal addresses are refused', function (string $host, array $dns, string $message): void {
    fakeDns($dns);

    expect(fn () => app(PublicUrlGuard::class)->addresses($host))->toThrow(RuntimeException::class, $message);
})->with([
    ['2130706433', ['2130706433' => ['127.0.0.1']], 'That host resolves to a private or reserved address.'],
    ['127.0.0.1.', ['127.0.0.1.' => ['127.0.0.1']], 'That host is not allowed.'],
    ['LOCALHOST', ['localhost' => ['93.184.216.34']], 'That host is not allowed.'],
    ['localhost.', ['localhost.' => ['127.0.0.1']], 'That host is not allowed.'],
    ['printer.local', ['printer.local' => ['93.184.216.34']], 'That host is not allowed.'],
    ['db.internal', ['db.internal' => ['93.184.216.34']], 'That host is not allowed.'],
    ['[::ffff:10.0.0.1]', [], 'That host resolves to a private or reserved address.'],
]);

test('hosts curl would rewrite before connecting are refused even for a public answer', function (string $host, bool $allowPrivate): void {
    fakeDns([strtolower($host) => ['93.184.216.34']]);

    expect(fn () => app(PublicUrlGuard::class)->addresses($host, $allowPrivate))
        ->toThrow(RuntimeException::class, 'That host is not allowed.');
})->with([
    'unicode' => ['bücher.example', false],
    'unicode, private allowed' => ['bücher.example', true],
    'percent-encoded' => ['a%62.example', false],
    'percent-encoded, private allowed' => ['a%62.example', true],
]);

test('punycode hosts are allowed', function (): void {
    fakeDns(['xn--bcher-kva.example' => ['93.184.216.34']]);

    expect(app(PublicUrlGuard::class)->addresses('xn--bcher-kva.example'))->toBe(['93.184.216.34']);
});

test('a trailing dot is refused as not allowed', function (): void {
    fakeDns(['example.com.' => ['93.184.216.34']]);

    expect(fn () => app(PublicUrlGuard::class)->addresses('example.com.'))
        ->toThrow(RuntimeException::class, 'That host is not allowed.');
});

test('a public host returns its addresses', function (): void {
    fakeDns(['example.com' => ['93.184.216.34']]);

    expect(app(PublicUrlGuard::class)->addresses('Example.COM'))->toBe(['93.184.216.34']);
});

test('an unresolvable host is refused', function (): void {
    fakeDns([]);

    expect(fn () => app(PublicUrlGuard::class)->addresses('nowhere.example'))
        ->toThrow(RuntimeException::class, 'That host could not be resolved.');
});

test('one private address among public ones refuses the host', function (): void {
    fakeDns(['mixed.example' => ['93.184.216.34', '10.0.0.5']]);

    expect(fn () => app(PublicUrlGuard::class)->addresses('mixed.example'))
        ->toThrow(RuntimeException::class, 'That host resolves to a private or reserved address.');
});

test('private networks can be allowed', function (): void {
    fakeDns(['n8n.internal' => ['10.0.0.5']]);

    expect(app(PublicUrlGuard::class)->addresses('n8n.internal', allowPrivate: true))->toBe(['10.0.0.5']);

    fakeDns([]);

    expect(fn () => app(PublicUrlGuard::class)->addresses('n8n.internal', allowPrivate: true))
        ->toThrow(RuntimeException::class, 'That host could not be resolved.');
});

test('the image and video fetchers refuse carrier-grade NAT addresses', function (): void {
    $message = 'That host resolves to a private or reserved address.';

    expect(fn () => (new SafeImageFetcher(new HttpFactory))->fetch('http://100.64.0.1/x'))
        ->toThrow(RuntimeException::class, $message);
    expect(fn () => (new SafeVideoFetcher(new HttpFactory))->fetch('http://100.64.0.1/x'))
        ->toThrow(RuntimeException::class, $message);
});

test('request options pin the connection to the checked address and turn off what could bypass it', function (string $url, array $dns, array $curl): void {
    fakeDns($dns);

    expect(app(PublicUrlGuard::class)->requestOptions($url))->toBe([
        'allow_redirects' => false,
        'proxy' => '',
        'decode_content' => false,
        'curl' => $curl,
    ]);
})->with([
    'https default port, host normalised' => ['https://CDN.Example.com/a.png', ['cdn.example.com' => ['1.2.3.4']], [CURLOPT_RESOLVE => ['cdn.example.com:443:1.2.3.4']]],
    'http default port' => ['http://cdn.example.com/a.png', ['cdn.example.com' => ['1.2.3.4']], [CURLOPT_RESOLVE => ['cdn.example.com:80:1.2.3.4']]],
    'explicit port' => ['http://cdn.example.com:8080/a.png', ['cdn.example.com' => ['1.2.3.4']], [CURLOPT_RESOLVE => ['cdn.example.com:8080:1.2.3.4']]],
    'ipv6 answer is bracketed' => ['https://cdn.example.com/a.png', ['cdn.example.com' => ['2606:4700::1111']], [CURLOPT_RESOLVE => ['cdn.example.com:443:[2606:4700::1111]']]],
    'ipv4 literal needs no pin' => ['http://1.2.3.4/a.png', [], []],
    'ipv6 literal needs no pin' => ['http://[2606:4700::1111]/a.png', [], []],
]);

test('request options refuse a url without a host or with an internal one', function (string $url, array $dns, string $message): void {
    fakeDns($dns);

    expect(fn () => app(PublicUrlGuard::class)->requestOptions($url))->toThrow(RuntimeException::class, $message);
})->with([
    'no host' => ['https:/in', [], 'That host is not allowed.'],
    'loopback name' => ['https://pinned.test/in', ['pinned.test' => ['127.0.0.1']], 'That host resolves to a private or reserved address.'],
    'trailing dot' => ['https://example.com./in', ['example.com.' => ['93.184.216.34']], 'That host is not allowed.'],
]);

test('request options allow private networks only when asked', function (): void {
    fakeDns(['n8n.internal' => ['10.0.0.5']]);

    expect(app(PublicUrlGuard::class)->requestOptions('http://n8n.internal:5678/hook', allowPrivate: true)['curl'])
        ->toBe([CURLOPT_RESOLVE => ['n8n.internal:5678:10.0.0.5']]);
});

test('request options pin every checked address, ipv4 first, so curl can fall back', function (): void {
    fakeDns(['cdn.example.com' => ['2606:4700::1111', '1.2.3.4', '1.2.3.5']]);

    expect(app(PublicUrlGuard::class)->requestOptions('https://cdn.example.com/a.png')['curl'])
        ->toBe([CURLOPT_RESOLVE => ['cdn.example.com:443:1.2.3.4,1.2.3.5,[2606:4700::1111]']]);
});

test('a nat64 address is as public as the ipv4 address it embeds', function (string $ip, bool $public): void {
    expect(app(PublicUrlGuard::class)->isPublic($ip))->toBe($public);
})->with([
    'public ipv4 inside' => ['64:ff9b::808:808', true],
    'bluesky-like ipv4 inside' => ['64:ff9b::12da:3528', true],
    'private ipv4 inside' => ['64:ff9b::a00:1', false],
    'loopback inside' => ['64:ff9b::7f00:1', false],
    'metadata inside' => ['64:ff9b::a9fe:a9fe', false],
    'local-use nat64 prefix' => ['64:ff9b:1::808:808', false],
]);

test('a sinkhole answer (the unspecified address) counts as not resolving, even with private networks allowed', function (array $answer, bool $allowPrivate): void {
    fakeDns(['blocked.example' => $answer]);

    expect(fn () => app(PublicUrlGuard::class)->addresses('blocked.example', $allowPrivate))
        ->toThrow(UnresolvableHostException::class);
})->with([
    'ipv4' => [['0.0.0.0'], false],
    'ipv6' => [['::'], false],
    'mixed with a public address' => [['93.184.216.34', '0.0.0.0'], false],
    'private networks allowed' => [['0.0.0.0'], true],
]);

test('the unspecified address written in the url is still refused as not allowed', function (): void {
    expect(fn () => app(PublicUrlGuard::class)->addresses('0.0.0.0'))
        ->toThrow(RefusedHostException::class);
});
