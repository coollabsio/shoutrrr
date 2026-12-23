<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\PostFormat;
use App\Models\ConnectedAccount;

/**
 * The publishing limits that apply to one connected account: the platform's
 * limits with this account's own overrides (an X Premium tier unlocks longer
 * text and video). Exposed to API and MCP clients so an agent can write within
 * bounds before it saves anything.
 */
final class AccountLimits
{
    /**
     * @return array{max_text_length: int, max_bytes: int|null, thread_max: int|null, max_media: int, requires_media: bool, allowed_mime: list<string>, max_media_bytes: int, max_image_dimensions: array{width: int, height: int}, allowed_video_mime: list<string>, max_video_bytes: int, max_video_duration_seconds: int, video_aspect_ratio_range: array{min: float, max: float}|null, combines_video_and_images: bool, allows_gif_with_other_media: bool, formats: list<string>}
     */
    public static function for(ConnectedAccount $account): array
    {
        $platform = $account->platform;
        $limits = $platform->limits();

        return [
            'max_text_length' => $account->maxTextLength(),
            'max_bytes' => $limits['maxBytes'],
            'thread_max' => $limits['threadMax'],
            'max_media' => $limits['maxMedia'],
            'requires_media' => $limits['requiresMedia'],
            'allowed_mime' => $limits['allowedMime'],
            'max_media_bytes' => $limits['maxMediaBytes'],
            'max_image_dimensions' => $limits['maxImageDimensions'],
            'allowed_video_mime' => $limits['allowedVideoMime'],
            'max_video_bytes' => $limits['maxVideoBytes'],
            'max_video_duration_seconds' => $account->maxVideoDurationSeconds(),
            'video_aspect_ratio_range' => $limits['videoAspectRatioRange'],
            'combines_video_and_images' => $platform->combinesVideoAndImages(),
            'allows_gif_with_other_media' => $platform->allowsGifWithOtherMedia(),
            'formats' => array_map(
                static fn (PostFormat $format): string => $format->value,
                PostFormat::forPlatform($platform),
            ),
        ];
    }
}
