<?php

declare(strict_types=1);

use App\Enums\Platform;
use App\Support\PostPermalink;

/** Mirrors resources/js/lib/posts/permalink.ts, branch by branch. */
test('it builds the public link of a published post', function (Platform $platform, ?string $handle, ?string $remoteId, ?string $url): void {
    expect(PostPermalink::for($platform, $handle, $remoteId))->toBe($url);
})->with([
    'X' => [Platform::X, 'jack', '123', 'https://x.com/jack/status/123'],
    'X with an @handle' => [Platform::X, '@jack', '123', 'https://x.com/jack/status/123'],
    'X with spaces around the handle' => [Platform::X, '@ jack ', '123', 'https://x.com/jack/status/123'],
    'X with no handle' => [Platform::X, null, '123', null],
    'X with an empty handle' => [Platform::X, '@', '123', null],
    'no remote id' => [Platform::X, 'jack', null, null],
    'an empty remote id' => [Platform::X, 'jack', '', null],
    'Bluesky' => [Platform::Bluesky, '@me.bsky.social', 'at://did:plc:abc/app.bsky.feed.post/3kxyz', 'https://bsky.app/profile/me.bsky.social/post/3kxyz'],
    'Bluesky with no handle' => [Platform::Bluesky, null, 'at://did:plc:abc/app.bsky.feed.post/3kxyz', null],
    'Bluesky with no record key' => [Platform::Bluesky, 'me.bsky.social', 'at://did:plc:abc/app.bsky.feed.post/', null],
    'LinkedIn needs no handle' => [Platform::LinkedIn, null, 'urn:li:share:42', 'https://www.linkedin.com/feed/update/urn:li:share:42/'],
    'LinkedIn with a non-URN id' => [Platform::LinkedIn, 'me', '42', null],
    'Facebook' => [Platform::Facebook, 'page', '1_2', null],
    'Instagram' => [Platform::Instagram, 'me', '1', null],
    'Threads' => [Platform::Threads, 'me', '1', null],
    'Discord' => [Platform::Discord, 'me', '1', null],
    'TikTok' => [Platform::TikTok, '@me', '7710962537105247510', 'https://www.tiktok.com/@me/video/7710962537105247510'],
    'TikTok with no handle' => [Platform::TikTok, null, '7710962537105247510', null],
    'TikTok with only a publish id' => [Platform::TikTok, 'me', 'v_pub_1', null],
]);
