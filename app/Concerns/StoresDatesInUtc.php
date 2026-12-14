<?php

declare(strict_types=1);

namespace App\Concerns;

/**
 * Eloquent writes a date's wall-clock time and drops its offset, so convert to the app timezone first.
 */
trait StoresDatesInUtc
{
    public function fromDateTime(mixed $value): ?string
    {
        return parent::fromDateTime(empty($value) ? $value : $this->asDateTime($value)->setTimezone(config('app.timezone')));
    }
}
