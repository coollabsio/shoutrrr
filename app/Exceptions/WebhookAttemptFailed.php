<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * Tells the webhook job's ThrottlesExceptions middleware that the receiver
 * failed: the failure counts toward the hold, then the job is put back for
 * `retryInMinutes`, or deleted when `final`. It never leaves the middleware.
 */
class WebhookAttemptFailed extends RuntimeException
{
    public function __construct(
        public readonly int $retryInMinutes = 0,
        public readonly bool $final = false,
    ) {
        parent::__construct('The webhook receiver did not accept the delivery.');
    }
}
