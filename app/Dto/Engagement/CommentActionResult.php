<?php

declare(strict_types=1);

namespace App\Dto\Engagement;

use App\Enums\EngagementStatus;
use App\Models\PostTargetReply;

/**
 * Outcome of a comment action (reply, like, unlike, delete).
 *
 * - `row` is our outgoing reply on a successful `reply`, or the acted-on
 *   comment for like/unlike; null on failure and after a delete.
 * - `background` is true when the reply was handed to `SendReply`: the row is
 *   in the `sending` state and the platform has not been called yet.
 * - `possiblySent` is true only for a `Failed` outcome after the platform
 *   request went out (the sync path), so a retry could post twice. Every guard
 *   that stops before the request leaves it false.
 */
final readonly class CommentActionResult
{
    public function __construct(
        public EngagementStatus $status,
        public ?string $message = null,
        public ?PostTargetReply $row = null,
        public bool $background = false,
        public bool $possiblySent = false,
    ) {}

    public static function ok(?PostTargetReply $row = null, bool $background = false): self
    {
        return new self(EngagementStatus::Ok, row: $row, background: $background);
    }

    /**
     * A failure reported before or without any platform request.
     */
    public static function refused(EngagementStatus $status, ?string $message): self
    {
        return new self($status, $message);
    }

    /**
     * A failure the platform reported after the request went out. Only a
     * generic `Failed` leaves the outcome uncertain; rate limits, auth and
     * unsupported responses are definite refusals.
     */
    public static function afterRequest(EngagementStatus $status, ?string $message): self
    {
        return new self($status, $message, possiblySent: $status === EngagementStatus::Failed);
    }

    public function isOk(): bool
    {
        return $this->status->isOk();
    }
}
