<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What a send endpoint tells IdempotentRequests to do with its key, regardless
 * of the response status: free it for a retry, or keep the response so a retry
 * replays it instead of sending again.
 */
enum IdempotencyDisposition
{
    /** The send definitely did not happen: the same key may retry. */
    case Release;

    /** The send happened or may have happened: replay this response. */
    case Store;
}
