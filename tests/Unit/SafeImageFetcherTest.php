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

test('pins curl resolution to the validated ip for hostnames (DNS-rebinding defense)', function (): void {
    $fetcher = new class(app(HttpFactory::class)) extends SafeImageFetcher
    {
        /**
         * @param  non-empty-list<string>  $ips
         * @return array<int, list<string>>
         */
        public function exposePin(string $host, string $scheme, string $url, array $ips): array
        {
            return $this->pinnedResolution($host, $scheme, $url, $ips);
        }
    };

    // Hostname → pin to the validated IP at the scheme's default port.
    expect($fetcher->exposePin('cdn.example.com', 'https', 'https://cdn.example.com/a.png', ['1.2.3.4']))
        ->toBe([CURLOPT_RESOLVE => ['cdn.example.com:443:1.2.3.4']]);

    // Explicit port is honoured.
    expect($fetcher->exposePin('cdn.example.com', 'http', 'http://cdn.example.com:8080/a.png', ['1.2.3.4']))
        ->toBe([CURLOPT_RESOLVE => ['cdn.example.com:8080:1.2.3.4']]);

    // IP-literal host needs no pinning (no name resolution at connect time).
    expect($fetcher->exposePin('1.2.3.4', 'http', 'http://1.2.3.4/a.png', ['1.2.3.4']))->toBe([]);
});

test('brackets IPv6 addresses in the curl resolution pin', function (): void {
    $fetcher = new class(app(HttpFactory::class)) extends SafeImageFetcher
    {
        /**
         * @param  non-empty-list<string>  $ips
         * @return array<int, list<string>>
         */
        public function exposePin(string $host, string $scheme, string $url, array $ips): array
        {
            return $this->pinnedResolution($host, $scheme, $url, $ips);
        }
    };

    // IPv6 addresses must be bracketed, or the CURLOPT_RESOLVE entry is unparseable
    // and curl silently falls back to its own DNS resolution.
    expect($fetcher->exposePin('cdn.example.com', 'https', 'https://cdn.example.com/a.png', ['2606:4700::1111']))
        ->toBe([CURLOPT_RESOLVE => ['cdn.example.com:443:[2606:4700::1111]']]);

    // IPv4 addresses stay unbracketed.
    expect($fetcher->exposePin('cdn.example.com', 'https', 'https://cdn.example.com/a.png', ['1.2.3.4']))
        ->toBe([CURLOPT_RESOLVE => ['cdn.example.com:443:1.2.3.4']]);
});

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
    'gzip, kept compressed so not an image' => [true, 'URL did not return a supported image'],
    'plain, aborted at the cap' => [false, 'Image exceeds the 8 MiB limit.'],
]);

test('an image redirect is refused and not followed', function (): void {
    allowLoopbackMediaHost();
    $elsewhere = startLocalHttpServer('file_put_contents(getenv("ROUTER_LOG"), "hit\n", FILE_APPEND);');
    $server = startLocalHttpServer('header("Location: http://127.0.0.1:'.$elsewhere['port'].'/a.png", true, 302);');

    try {
        expect(fn () => app(SafeImageFetcher::class)->fetch("http://media.test:{$server['port']}/a.png"))
            ->toThrow(RuntimeException::class, 'HTTP 302');
        expect((string) file_get_contents($elsewhere['log']))->toBe('');
    } finally {
        ($server['stop'])();
        ($elsewhere['stop'])();
    }
});
