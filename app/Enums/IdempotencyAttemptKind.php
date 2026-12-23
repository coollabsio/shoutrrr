<?php

declare(strict_types=1);

namespace App\Enums;

enum IdempotencyAttemptKind
{
    /** First use of the key: run the request, then complete or release it. */
    case Proceed;

    /** Same key and request already completed: return the stored response. */
    case Replay;

    /** Same key, different request: refuse. */
    case Mismatch;

    /** Same key and request still running: ask the client to retry shortly. */
    case InFlight;
}
