<?php

declare(strict_types=1);

namespace App\Dto\Messaging;

use App\Enums\EngagementStatus;
use App\Models\DirectMessage;

/**
 * Outcome of sending a direct message.
 *
 * - `row` is our outgoing message on success, or the row recording an
 *   attachment that landed before the send failed (Meta text-after-media).
 * - `possiblySent` is true when a retry could deliver something twice: a
 *   `Failed` outcome after the platform request went out, or any failure after
 *   an attachment already landed. Guards that stop before the request leave it
 *   false.
 * - `windowClosed` marks the platform's reply window having expired; REST maps
 *   it to 409, the web keeps its `unsupported` response.
 * - `retryAfter` is the platform's rate-limit hint in seconds.
 */
final readonly class MessageActionResult
{
    private function __construct(
        public EngagementStatus $status,
        public ?string $message = null,
        public ?DirectMessage $row = null,
        public ?int $retryAfter = null,
        public bool $possiblySent = false,
        public bool $windowClosed = false,
    ) {}

    public static function ok(DirectMessage $row): self
    {
        return new self(EngagementStatus::Ok, row: $row);
    }

    /**
     * A failure reported before any platform request.
     */
    public static function refused(EngagementStatus $status, ?string $message): self
    {
        return new self($status, $message);
    }

    public static function windowClosed(): self
    {
        return new self(EngagementStatus::Unsupported, 'The 24-hour reply window has closed.', windowClosed: true);
    }

    /**
     * A failure the platform reported after the request went out. Only a
     * generic `Failed` leaves the outcome uncertain.
     */
    public static function afterRequest(EngagementStatus $status, ?string $message, ?int $retryAfter = null): self
    {
        return new self($status, $message, retryAfter: $retryAfter, possiblySent: $status === EngagementStatus::Failed);
    }

    /**
     * The attachment landed, then the text failed. Whatever the status, even a
     * definite one like rate limited, a retry would deliver the attachment again.
     */
    public static function partiallySent(EngagementStatus $status, ?string $message, ?int $retryAfter, ?DirectMessage $row): self
    {
        return new self($status, $message, $row, $retryAfter, possiblySent: true);
    }

    public function isOk(): bool
    {
        return $this->status->isOk();
    }
}
