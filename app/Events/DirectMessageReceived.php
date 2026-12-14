<?php

declare(strict_types=1);

namespace App\Events;

use App\Models\DirectMessage;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * An import stored an inbound message we did not have yet. `newConversation` is
 * true while its conversation is being imported for the first time, when most of
 * what arrives is history.
 */
final readonly class DirectMessageReceived implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public DirectMessage $message, public bool $newConversation) {}
}
