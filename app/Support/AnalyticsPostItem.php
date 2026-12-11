<?php

declare(strict_types=1);

namespace App\Support;

use App\Services\Analytics\AnalyticsReport;

/**
 * Serialises one {@see AnalyticsReport::postPerformance()}
 * item for REST and MCP. The report keeps `published_at` as a Carbon instance
 * for the keyset cursor; this is the edge where it becomes ISO 8601.
 */
final class AnalyticsPostItem
{
    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    public static function make(array $item): array
    {
        $publishedAt = $item['published_at'] ?? null;

        return [
            ...$item,
            'published_at' => $publishedAt instanceof \DateTimeInterface ? $publishedAt->format(\DATE_ATOM) : null,
        ];
    }
}
