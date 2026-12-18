<?php

use App\Support\SafeImageFetcher;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Http;

test('rejects non-http(s) schemes', function (): void {
    $fetcher = new SafeImageFetcher(app(HttpFactory::class));
    expect(fn () => $fetcher->fetch('ftp://example.com/x.png'))->toThrow(RuntimeException::class);
});

test('rejects private and loopback hosts', function (): void {
    $fetcher = new SafeImageFetcher(app(HttpFactory::class));
    expect(fn () => $fetcher->fetch('http://localhost/x.png'))->toThrow(RuntimeException::class);
    expect(fn () => $fetcher->fetch('http://127.0.0.1/x.png'))->toThrow(RuntimeException::class);
    expect(fn () => $fetcher->fetch('http://169.254.169.254/latest/meta-data'))->toThrow(RuntimeException::class);
    expect(fn () => $fetcher->fetch('http://192.168.1.10/x.png'))->toThrow(RuntimeException::class);
});

test('fetches a public image and returns its bytes and mime', function (): void {
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
    // example.com resolves to public IPs; Http::fake intercepts the HTTP call.
    Http::fake(['https://example.com/*' => Http::response($png, 200, ['Content-Type' => 'image/png'])]);

    $fetcher = new SafeImageFetcher(app(HttpFactory::class));
    $result = $fetcher->fetch('https://example.com/a.png');

    expect($result['mime'])->toBe('image/png');
    expect($result['bytes'])->toBe($png);
});

test('pins curl resolution to the validated ip for hostnames (DNS-rebinding defense)', function (string $url, array $dns, array $curl): void {
    fakeDns($dns);
    $sent = [];
    Http::fake(function ($request, array $options) use (&$sent) {
        $sent[] = $options['curl'] ?? null;

        return Http::response(transparentPng());
    });

    app(SafeImageFetcher::class)->fetch($url);

    expect($sent)->toBe([$curl]);
})->with([
    // Hostname: pin to the validated IP at the scheme's default port.
    'default port' => ['https://cdn.example.com/a.png', ['cdn.example.com' => ['1.2.3.4']], [CURLOPT_RESOLVE => ['cdn.example.com:443:1.2.3.4']]],
    // Explicit port is honoured.
    'explicit port' => ['http://cdn.example.com:8080/a.png', ['cdn.example.com' => ['1.2.3.4']], [CURLOPT_RESOLVE => ['cdn.example.com:8080:1.2.3.4']]],
    // IP-literal host needs no pinning (no name resolution at connect time).
    'ip literal' => ['http://1.2.3.4/a.png', [], []],
]);

test('brackets IPv6 addresses in the curl resolution pin', function (string $ip, string $pinned): void {
    fakeDns(['cdn.example.com' => [$ip]]);
    $sent = [];
    Http::fake(function ($request, array $options) use (&$sent) {
        $sent[] = $options['curl'] ?? null;

        return Http::response(transparentPng());
    });

    app(SafeImageFetcher::class)->fetch('https://cdn.example.com/a.png');

    // Unbracketed, the CURLOPT_RESOLVE entry is unparseable and curl silently
    // falls back to its own DNS resolution.
    expect($sent)->toBe([[CURLOPT_RESOLVE => ["cdn.example.com:443:{$pinned}"]]]);
})->with([
    'ipv6 is bracketed' => ['2606:4700::1111', '[2606:4700::1111]'],
    'ipv4 stays unbracketed' => ['1.2.3.4', '1.2.3.4'],
]);

test('a proxy environment variable cannot carry the image request past the address pin', function (): void {
    allowLoopbackMediaHost();
    $png = (string) tempnam(sys_get_temp_dir(), 'png');
    file_put_contents($png, transparentPng());
    $target = startLocalHttpServer('header("Content-Type: image/png"); readfile('.var_export($png, true).');');
    $proxy = startLocalHttpServer('echo "proxy";');

    try {
        $result = withEnvironmentProxy(
            "http://127.0.0.1:{$proxy['port']}",
            fn () => app(SafeImageFetcher::class)->fetch("http://media.test:{$target['port']}/a.png"),
        );

        expect($result['mime'])->toBe('image/png');
    } finally {
        ($target['stop'])();
        ($proxy['stop'])();
        @unlink($png);
    }
});

test('an image body past the cap is stopped while streaming, compressed or not', function (bool $compressed, string $message): void {
    allowLoopbackMediaHost();
    $file = $compressed ? gzipBombFile(64 * 1024 * 1024) : (string) tempnam(sys_get_temp_dir(), 'big');
    if (! $compressed) {
        $handle = fopen($file, 'wb');
        for ($i = 0; $i < 64; $i++) {
            fwrite($handle, str_repeat("\0", 1024 * 1024));
        }
        fclose($handle);
    }
    $encoding = $compressed ? 'header("Content-Encoding: gzip");' : '';
    $server = startLocalHttpServer($encoding.' header("Content-Type: image/png"); readfile('.var_export($file, true).');');

    try {
        $fetch = fn () => app(SafeImageFetcher::class)->fetch("http://media.test:{$server['port']}/a.png");

        expect($fetch)->toThrow(RuntimeException::class, $message)
            ->and(peakMemoryDuring($fetch))->toBeLessThan(24 * 1024 * 1024);
    } finally {
        ($server['stop'])();
        @unlink($file);
    }
})->with([
    'gzip, unpacked past the cap' => [true, 'Image exceeds the 8 MiB limit.'],
    'plain, aborted at the cap' => [false, 'Image exceeds the 8 MiB limit.'],
]);

test('an image redirect is followed, each hop pinned to its own checked address', function (): void {
    allowLoopbackMediaHost();
    $png = transparentPng();
    $file = (string) tempnam(sys_get_temp_dir(), 'png');
    file_put_contents($file, $png);
    $elsewhere = startLocalHttpServer('file_put_contents(getenv("ROUTER_LOG"), "hit\n", FILE_APPEND); header("Content-Type: image/png"); readfile('.var_export($file, true).');');
    $server = startLocalHttpServer('header("Location: http://media.test:'.$elsewhere['port'].'/b.png", true, 302);');

    try {
        $result = app(SafeImageFetcher::class)->fetch("http://media.test:{$server['port']}/a.png");

        expect($result['bytes'])->toBe($png)
            ->and((string) file_get_contents($elsewhere['log']))->toBe("hit\n");
    } finally {
        ($server['stop'])();
        ($elsewhere['stop'])();
        @unlink($file);
    }
});

test('an image redirect hop is checked and pinned like the first request', function (): void {
    fakeDns(['cdn.example.com' => ['93.184.216.34'], 'img.example.net' => ['93.184.216.35']]);
    $sent = [];
    Http::fake(function ($request, array $options) use (&$sent) {
        $sent[] = [$request->url(), $options['curl'][CURLOPT_RESOLVE] ?? null, $options['proxy'] ?? null];

        return str_contains($request->url(), 'cdn.example.com')
            ? Http::response('', 301, ['Location' => 'https://img.example.net/b.png'])
            : Http::response(transparentPng(), 200, ['Content-Type' => 'image/png']);
    });

    app(SafeImageFetcher::class)->fetch('https://cdn.example.com/a.png');

    expect($sent)->toBe([
        ['https://cdn.example.com/a.png', ['cdn.example.com:443:93.184.216.34'], ''],
        ['https://img.example.net/b.png', ['img.example.net:443:93.184.216.35'], ''],
    ]);
});

test('an image redirect to an internal address or too many hops away is refused', function (array $chain, string $message): void {
    fakeDns(['cdn.example.com' => ['93.184.216.34'], 'internal.example' => ['10.0.0.5']], othersPublic: true);
    $requested = [];
    Http::fake(function ($request) use (&$requested, $chain) {
        $requested[] = $request->url();
        $next = $chain[$request->url()] ?? null;

        return $next !== null
            ? Http::response('', 302, ['Location' => $next])
            : Http::response(transparentPng(), 200, ['Content-Type' => 'image/png']);
    });

    expect(fn () => app(SafeImageFetcher::class)->fetch('https://cdn.example.com/a.png'))
        ->toThrow(RuntimeException::class, $message);
    expect(array_filter($requested, fn (string $url): bool => str_contains($url, 'internal.example')))->toBe([]);
})->with([
    'internal address' => [['https://cdn.example.com/a.png' => 'https://internal.example/latest/meta-data'], 'private or reserved address'],
    'four hops' => [[
        'https://cdn.example.com/a.png' => 'https://cdn.example.com/1.png',
        'https://cdn.example.com/1.png' => 'https://cdn.example.com/2.png',
        'https://cdn.example.com/2.png' => 'https://cdn.example.com/3.png',
        'https://cdn.example.com/3.png' => 'https://cdn.example.com/4.png',
    ], 'Could not'],
    'non-http scheme' => [['https://cdn.example.com/a.png' => 'file:///etc/passwd'], 'Could not'],
]);

test('an image the server compressed unasked is unpacked', function (string $encoding, Closure $encode): void {
    fakeDns(['cdn.example.com' => ['93.184.216.34']]);
    Http::fake(['*' => Http::response($encode(transparentPng()), 200, ['Content-Encoding' => $encoding])]);

    $result = app(SafeImageFetcher::class)->fetch('https://cdn.example.com/a.png');

    expect($result['bytes'])->toBe(transparentPng())
        ->and($result['mime'])->toBe('image/png');
})->with([
    'gzip' => ['gzip', fn (string $bytes): string => gzencode($bytes)],
    'x-gzip' => ['x-gzip', fn (string $bytes): string => gzencode($bytes)],
    'deflate' => ['deflate', fn (string $bytes): string => gzcompress($bytes)],
    'raw deflate' => ['deflate', fn (string $bytes): string => gzdeflate($bytes)],
]);

test('an image in an encoding that cannot be unpacked is refused', function (string $encoding, string $body): void {
    fakeDns(['cdn.example.com' => ['93.184.216.34']]);
    Http::fake(['*' => Http::response($body, 200, ['Content-Encoding' => $encoding])]);

    expect(fn () => app(SafeImageFetcher::class)->fetch('https://cdn.example.com/a.png'))
        ->toThrow(RuntimeException::class);
})->with([
    'unsupported' => ['br', 'whatever'],
    'corrupt gzip' => ['gzip', 'not gzip at all'],
    'truncated gzip' => ['gzip', substr((string) gzencode(str_repeat('x', 4096)), 0, 20)],
]);

test('curl falls back to the next checked address when the first does not answer', function (): void {
    allowLoopbackMediaHost(['127.0.0.2', '127.0.0.1']);
    $png = (string) tempnam(sys_get_temp_dir(), 'png');
    file_put_contents($png, transparentPng());
    $server = startLocalHttpServer('header("Content-Type: image/png"); readfile('.var_export($png, true).');');

    try {
        expect(app(SafeImageFetcher::class)->fetch("http://media.test:{$server['port']}/a.png")['mime'])->toBe('image/png');
    } finally {
        ($server['stop'])();
        @unlink($png);
    }
});
