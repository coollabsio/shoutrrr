<?php

declare(strict_types=1);

namespace App\Services\Posts;

use RuntimeException;

/**
 * A post that is publishing or was sent keeps the text and targets it went out
 * with: an edit could drop the target that holds a live copy, or change what a
 * running job sends.
 */
final class PostNotEditableException extends RuntimeException
{
    public const string MESSAGE = 'Only drafts and scheduled posts can be edited.';

    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }
}
