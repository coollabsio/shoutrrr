<?php

declare(strict_types=1);

namespace App\Events;

use App\Models\Post;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A scheduled post passed its window and will not be sent.
 */
final readonly class PostMissed implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public Post $post) {}
}
