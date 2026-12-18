<?php

declare(strict_types=1);

namespace App\Events;

use App\Models\Post;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Every target of a publishing post has settled. The post's status says how it went.
 */
final readonly class PostFinished implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public Post $post) {}
}
