<?php

declare(strict_types=1);

namespace App\Events;

use App\Models\PostTargetReply;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * An import stored a comment we did not have yet. It can still be one the
 * connected account wrote itself.
 */
final readonly class CommentReceived implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public PostTargetReply $comment) {}
}
