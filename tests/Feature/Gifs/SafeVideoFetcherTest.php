<?php

use App\Enums\Platform;
use App\Support\SafeVideoFetcher;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/** Minimal ISO-BMFF header: 4-byte size, then 'ftyp'. */
function fakeMp4Bytes(int $padding = 1024): string
{
    return "\x00\x00\x00\x20".'ftypisom'.str_repeat("\x00", $padding);
}

test('fetches a valid mp4', function () {
    Http::fake(['https://example.com/*' => Http::response(fakeMp4Bytes())]);

    $result = app(SafeVideoFetcher::class)->fetch('https://example.com/clip.mp4');

    expect($result['mime'])->toBe('video/mp4')
        ->and($result['bytes'])->toStartWith("\x00\x00\x00\x20".'ftyp');
});

test('rejects a non-http scheme', function () {
    expect(fn () => app(SafeVideoFetcher::class)->fetch('file:///etc/passwd'))
        ->toThrow(RuntimeException::class);
});

test('rejects localhost', function () {
    expect(fn () => app(SafeVideoFetcher::class)->fetch('http://localhost/clip.mp4'))
        ->toThrow(RuntimeException::class);
});

test('rejects a private address', function () {
    expect(fn () => app(SafeVideoFetcher::class)->fetch('http://127.0.0.1/clip.mp4'))
        ->toThrow(RuntimeException::class);
});

test('rejects bytes that are not an mp4', function () {
    Http::fake(['https://example.com/*' => Http::response(str_repeat('A', 2048))]);

    expect(fn () => app(SafeVideoFetcher::class)->fetch('https://example.com/not-a-clip.mp4'))
        ->toThrow(RuntimeException::class, 'not a valid MP4');
});

test('rejects an oversize body', function () {
    // Platform::maxVideoBytesCeiling() is 1 GiB in production, which would
    // require an ~1 GiB fixture (and multiple in-memory copies of it via
    // Http::fake()/Response::body()) to exercise honestly — too heavy for
    // CI regardless of PHP's memory_limit. Override the ceiling via config
    // for this test only, matching StorePostMediaRequest::withinPixelCeiling()'s
    // `config('media.max_image_pixels', ...)` convention, so a small fixture
    // can deterministically exceed it on any machine.
    config()->set('media.max_video_bytes', 2048);

    Http::fake(['https://example.com/*' => Http::response(fakeMp4Bytes(4096))]);

    expect(fn () => app(SafeVideoFetcher::class)->fetch('https://example.com/huge.mp4'))
        ->toThrow(RuntimeException::class);
});

test('rejects when the connection fails, without leaking the raw cURL message', function () {
    Http::fake(function () {
        throw new ConnectionException('cURL error 6: Could not resolve host: example.com');
    });

    expect(fn () => app(SafeVideoFetcher::class)->fetch('https://example.com/clip.mp4'))
        ->toThrow(RuntimeException::class, 'Could not connect to the video host.');
});

test('pins curl resolution to the validated ip for hostnames (DNS-rebinding defense)', function (string $url, array $dns, array $curl): void {
    fakeDns($dns);
    $sent = [];
    Http::fake(function ($request, array $options) use (&$sent) {
        $sent[] = $options['curl'] ?? null;

        return Http::response(fakeMp4Bytes());
    });

    app(SafeVideoFetcher::class)->fetch($url);

    expect($sent)->toBe([$curl]);
})->with([
    // Hostname: pin to the validated IP at the scheme's default port.
    'default port' => ['https://cdn.example.com/clip.mp4', ['cdn.example.com' => ['1.2.3.4']], [CURLOPT_RESOLVE => ['cdn.example.com:443:1.2.3.4']]],
    // Explicit port is honoured.
    'explicit port' => ['http://cdn.example.com:8080/clip.mp4', ['cdn.example.com' => ['1.2.3.4']], [CURLOPT_RESOLVE => ['cdn.example.com:8080:1.2.3.4']]],
    // IP-literal host needs no pinning (no name resolution at connect time).
    'ip literal' => ['http://1.2.3.4/clip.mp4', [], []],
]);

test('brackets IPv6 addresses in the curl resolution pin', function (string $ip, string $pinned): void {
    fakeDns(['cdn.example.com' => [$ip]]);
    $sent = [];
    Http::fake(function ($request, array $options) use (&$sent) {
        $sent[] = $options['curl'] ?? null;

        return Http::response(fakeMp4Bytes());
    });

    app(SafeVideoFetcher::class)->fetch('https://cdn.example.com/clip.mp4');

    // Unbracketed, the CURLOPT_RESOLVE entry is unparseable and curl silently
    // falls back to its own DNS resolution.
    expect($sent)->toBe([[CURLOPT_RESOLVE => ["cdn.example.com:443:{$pinned}"]]]);
})->with([
    'ipv6 is bracketed' => ['2606:4700::1111', '[2606:4700::1111]'],
    'ipv4 stays unbracketed' => ['1.2.3.4', '1.2.3.4'],
]);

test('fetchToFile streams a valid mp4 to the given path', function () {
    Http::fake(['https://example.com/*' => Http::response(fakeMp4Bytes())]);
    $path = tempnam(sys_get_temp_dir(), 'test');

    app(SafeVideoFetcher::class)->fetchToFile('https://example.com/video.mp4', $path);

    expect(file_get_contents($path))->toBe(fakeMp4Bytes());
    @unlink($path);
});

test('fetchToFile rejects an oversize or non-mp4 download', function (string $body) {
    config()->set('media.max_video_bytes', 2048);
    Http::fake(['https://example.com/*' => Http::response($body)]);
    $path = tempnam(sys_get_temp_dir(), 'test');

    expect(fn () => app(SafeVideoFetcher::class)->fetchToFile('https://example.com/video.mp4', $path))
        ->toThrow(RuntimeException::class);
    @unlink($path);
})->with([
    'oversize' => [fakeMp4Bytes(4096)],
    'not an mp4' => [str_repeat('A', 1024)],
]);

test('a proxy environment variable cannot carry a video request past the address pin', function (string $method): void {
    allowLoopbackMediaHost();
    $mp4 = (string) tempnam(sys_get_temp_dir(), 'mp4');
    file_put_contents($mp4, fakeMp4Bytes());
    $target = startLocalHttpServer('readfile('.var_export($mp4, true).');');
    $proxy = startLocalHttpServer('echo "proxy";');
    $path = (string) tempnam(sys_get_temp_dir(), 'test');

    try {
        $url = "http://media.test:{$target['port']}/clip.mp4";
        $bytes = withEnvironmentProxy("http://127.0.0.1:{$proxy['port']}", function () use ($method, $url, $path): string {
            if ($method === 'fetch') {
                return app(SafeVideoFetcher::class)->fetch($url)['bytes'];
            }

            app(SafeVideoFetcher::class)->fetchToFile($url, $path);

            return (string) file_get_contents($path);
        });

        expect($bytes)->toBe(fakeMp4Bytes());
    } finally {
        ($target['stop'])();
        ($proxy['stop'])();
        @unlink($mp4);
        @unlink($path);
    }
})->with(['fetch', 'fetchToFile']);

test('fetch stops a clip past the cap while streaming, compressed or not', function (bool $compressed, string $message): void {
    allowLoopbackMediaHost();
    config()->set('media.max_video_bytes', 1024 * 1024);
    $file = $compressed ? gzipBombFile(64 * 1024 * 1024) : (string) tempnam(sys_get_temp_dir(), 'big');
    if (! $compressed) {
        file_put_contents($file, fakeMp4Bytes(64 * 1024 * 1024));
    }
    $encoding = $compressed ? 'header("Content-Encoding: gzip");' : '';
    $server = startLocalHttpServer($encoding.' readfile('.var_export($file, true).');');

    try {
        $fetch = fn () => app(SafeVideoFetcher::class)->fetch("http://media.test:{$server['port']}/clip.mp4");

        expect($fetch)->toThrow(RuntimeException::class, $message)
            ->and(peakMemoryDuring($fetch))->toBeLessThan(24 * 1024 * 1024);
    } finally {
        ($server['stop'])();
        @unlink($file);
    }
})->with([
    'gzip, unpacked past the cap' => [true, 'Clip exceeds the maximum allowed video size.'],
    'plain, aborted at the cap' => [false, 'Clip exceeds the maximum allowed video size.'],
]);

test('fetch keeps a clip in memory only up to its in-memory cap, whatever the video ceiling', function (): void {
    allowLoopbackMediaHost();
    $server = startLocalHttpServer('echo "\x00\x00\x00\x20ftypisom"; $chunk = str_repeat("\0", 1024 * 1024); for ($i = 0; $i < 40; $i++) { echo $chunk; }');

    try {
        $fetch = fn () => app(SafeVideoFetcher::class)->fetch("http://media.test:{$server['port']}/clip.mp4");

        expect(config('media.max_video_bytes', Platform::maxVideoBytesCeiling()))->toBeGreaterThan(40 * 1024 * 1024)
            ->and($fetch)->toThrow(RuntimeException::class, 'Clip exceeds the maximum allowed video size.')
            ->and(peakMemoryDuring($fetch))->toBeLessThan(40 * 1024 * 1024);
    } finally {
        ($server['stop'])();
    }
});

test('fetchToFile never writes more than the cap for a compressed clip', function (): void {
    allowLoopbackMediaHost();
    config()->set('media.max_video_bytes', 1024 * 1024);
    $bomb = gzipBombFile(64 * 1024 * 1024);
    $server = startLocalHttpServer('header("Content-Encoding: gzip"); readfile('.var_export($bomb, true).');');
    $path = (string) tempnam(sys_get_temp_dir(), 'test');

    try {
        expect(fn () => app(SafeVideoFetcher::class)->fetchToFile("http://media.test:{$server['port']}/clip.mp4", $path))
            ->toThrow(RuntimeException::class, 'Video exceeds the maximum allowed video size.');

        clearstatcache();
        expect((int) @filesize($path))->toBeLessThanOrEqual(1024 * 1024 + 256 * 1024);
    } finally {
        ($server['stop'])();
        @unlink($bomb);
        @unlink($path);
    }
});

test('a video redirect is followed, each hop pinned to its own checked address', function (string $method): void {
    fakeDns(['cdn.example.com' => ['93.184.216.34'], 'video.example.net' => ['93.184.216.35']]);
    $sent = [];
    Http::fake(function ($request, array $options) use (&$sent) {
        $sent[] = [$request->url(), $options['curl'][CURLOPT_RESOLVE] ?? null];

        return str_contains($request->url(), 'cdn.example.com')
            ? Http::response('', 302, ['Location' => 'https://video.example.net/clip.mp4'])
            : Http::response(fakeMp4Bytes());
    });
    $path = (string) tempnam(sys_get_temp_dir(), 'test');

    try {
        if ($method === 'fetch') {
            $bytes = app(SafeVideoFetcher::class)->fetch('https://cdn.example.com/clip.mp4')['bytes'];
        } else {
            app(SafeVideoFetcher::class)->fetchToFile('https://cdn.example.com/clip.mp4', $path);
            $bytes = (string) file_get_contents($path);
        }

        expect($bytes)->toBe(fakeMp4Bytes())
            ->and($sent)->toBe([
                ['https://cdn.example.com/clip.mp4', ['cdn.example.com:443:93.184.216.34']],
                ['https://video.example.net/clip.mp4', ['video.example.net:443:93.184.216.35']],
            ]);
    } finally {
        @unlink($path);
    }
})->with(['fetch', 'fetchToFile']);

test('a video redirect to an internal address is refused', function (string $method): void {
    fakeDns(['cdn.example.com' => ['93.184.216.34'], 'internal.example' => ['10.0.0.5']]);
    $requested = [];
    Http::fake(function ($request) use (&$requested) {
        $requested[] = $request->url();

        return Http::response('', 302, ['Location' => 'https://internal.example/clip.mp4']);
    });
    $path = (string) tempnam(sys_get_temp_dir(), 'test');

    try {
        $fetch = $method === 'fetch'
            ? fn () => app(SafeVideoFetcher::class)->fetch('https://cdn.example.com/clip.mp4')
            : fn () => app(SafeVideoFetcher::class)->fetchToFile('https://cdn.example.com/clip.mp4', $path);

        expect($fetch)->toThrow(RuntimeException::class, 'private or reserved address');
        expect($requested)->toBe(['https://cdn.example.com/clip.mp4']);
    } finally {
        @unlink($path);
    }
})->with(['fetch', 'fetchToFile']);

test('a clip the server compressed unasked is unpacked', function (string $method): void {
    fakeDns(['cdn.example.com' => ['93.184.216.34']]);
    Http::fake(['*' => Http::response(gzencode(fakeMp4Bytes()), 200, ['Content-Encoding' => 'gzip'])]);
    $path = (string) tempnam(sys_get_temp_dir(), 'test');

    try {
        if ($method === 'fetch') {
            $bytes = app(SafeVideoFetcher::class)->fetch('https://cdn.example.com/clip.mp4')['bytes'];
        } else {
            app(SafeVideoFetcher::class)->fetchToFile('https://cdn.example.com/clip.mp4', $path);
            $bytes = (string) file_get_contents($path);
        }

        expect($bytes)->toBe(fakeMp4Bytes());
    } finally {
        @unlink($path);
    }
})->with(['fetch', 'fetchToFile']);
