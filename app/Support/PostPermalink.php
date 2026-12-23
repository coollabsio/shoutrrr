<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\Platform;

/**
 * Public URL of a published post on its platform, or null when one can't be
 * built. Keep the rules in step with resources/js/lib/posts/permalink.ts.
 */
final class PostPermalink
{
    public static function for(Platform $platform, ?string $handle, ?string $remoteId): ?string
    {
        if ($remoteId === null || $remoteId === '') {
            return null;
        }

        $handle = mb_trim((string) preg_replace('/^@/', '', $handle ?? ''));

        return match ($platform) {
            Platform::Bluesky => self::bluesky($handle, $remoteId),
            Platform::X => $handle !== '' ? "https://x.com/{$handle}/status/{$remoteId}" : null,
            Platform::LinkedIn => str_starts_with($remoteId, 'urn:li:')
                ? "https://www.linkedin.com/feed/update/{$remoteId}/"
                : null,
            // A public post is stored under its numeric post id; a private post or
            // an inbox draft only has a publish id, which has no page.
            Platform::TikTok => $handle !== '' && preg_match('/^\d+$/D', $remoteId) === 1
                ? "https://www.tiktok.com/@{$handle}/video/{$remoteId}"
                : null,
            default => null,
        };
    }

    /**
     * The remote id is an AT-URI: at://did/app.bsky.feed.post/<rkey>.
     */
    private static function bluesky(string $handle, string $remoteId): ?string
    {
        $rkey = last(explode('/', $remoteId));

        return $handle !== '' && $rkey !== ''
            ? "https://bsky.app/profile/{$handle}/post/{$rkey}"
            : null;
    }
}
