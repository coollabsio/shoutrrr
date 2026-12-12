<?php

declare(strict_types=1);

namespace App\Services\Engagement;

use App\Enums\EngagementStatus;
use RuntimeException;

class EngagementActionFailed extends RuntimeException
{
    public function __construct(public readonly EngagementStatus $status, public readonly ?string $detail)
    {
        parent::__construct($detail ?? $status->value);
    }
}
