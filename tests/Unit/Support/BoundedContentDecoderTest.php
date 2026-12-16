<?php

declare(strict_types=1);

use App\Support\BoundedContentDecoder;

test('a deflate body is unpacked whether it is zlib-wrapped or raw', function (string $body): void {
    $text = str_repeat('shoutrrr ', 2000);
    $path = (string) tempnam(sys_get_temp_dir(), 'deflate');
    file_put_contents($path, $body);

    try {
        app(BoundedContentDecoder::class)->decodeFile($path, 'deflate', 1024 * 1024, 'Too large.');

        expect(app(BoundedContentDecoder::class)->decode($body, 'deflate', 1024 * 1024, 'Too large.'))->toBe($text)
            ->and((string) file_get_contents($path))->toBe($text);
    } finally {
        @unlink($path);
    }
})->with([
    'zlib-wrapped' => [(string) gzcompress(str_repeat('shoutrrr ', 2000))],
    'raw' => [(string) gzdeflate(str_repeat('shoutrrr ', 2000))],
]);

test('a raw deflate body that unpacks past the cap is refused', function (): void {
    $bomb = (string) gzdeflate(str_repeat("\0", 4 * 1024 * 1024));

    expect(fn () => app(BoundedContentDecoder::class)->decode($bomb, 'deflate', 1024 * 1024, 'Too large.'))
        ->toThrow(RuntimeException::class, 'Too large.');
});

test('a body that is neither zlib nor raw deflate is refused', function (string $body): void {
    expect(fn () => app(BoundedContentDecoder::class)->decode($body, 'deflate', 1024 * 1024, 'Too large.'))
        ->toThrow(RuntimeException::class, 'could not be unpacked');
})->with([
    'garbage' => ["\xff\xff\xff\xff not deflate"],
    'empty' => [''],
    'truncated raw' => [substr((string) gzdeflate(str_repeat('shoutrrr ', 2000)), 0, 10)],
]);
