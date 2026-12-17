<?php

declare(strict_types=1);

namespace App\Services\Repost;

use App\Models\PostTarget;

class EngagementScore
{
    public function for(PostTarget $target): int
    {
        $likes = (int) $target->likes;

        return $likes + 2 * ($target->engagement() - $likes);
    }
}
