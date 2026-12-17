<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\EngagementStatus;
use App\Enums\IdempotencyDisposition;

final class SendDisposition
{
    /**
     * Store the key for a successful send or one that may have gone out;
     * release it for anything that definitely did not send.
     */
    public static function for(EngagementStatus $status, bool $possiblySent): IdempotencyDisposition
    {
        return $status === EngagementStatus::Ok || $possiblySent
            ? IdempotencyDisposition::Store
            : IdempotencyDisposition::Release;
    }
}
