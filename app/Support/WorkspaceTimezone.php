<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\PostingSchedule;

/**
 * The IANA timezone a workspace's posting slots (and best-time buckets) use:
 * its posting schedule's, falling back to the app timezone.
 */
class WorkspaceTimezone
{
    public static function for(string $workspaceId): string
    {
        return PostingSchedule::query()->where('workspace_id', $workspaceId)->value('timezone')
            ?? (string) config('app.timezone');
    }
}
