<?php

declare(strict_types=1);

namespace App\Services\Api;

use App\Enums\IdempotencyAttemptKind;
use App\Models\IdempotencyKey;

/**
 * What IdempotencyStore::begin() decided for one keyed request. The record is
 * the claimed row for Proceed and the stored response for Replay.
 */
final readonly class IdempotencyAttempt
{
    public function __construct(
        public IdempotencyAttemptKind $kind,
        public ?IdempotencyKey $record = null,
    ) {}
}
