<?php

declare(strict_types=1);

namespace App\Events;

use App\Models\ConnectedAccount;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * An account stopped working and has to be reconnected.
 */
final readonly class ConnectedAccountNeedsAttention implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public ConnectedAccount $account) {}
}
