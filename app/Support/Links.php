<?php

declare(strict_types=1);

namespace App\Support;

class Links
{
    public const string PATTERN = '#(?<![@A-Za-z0-9._-])((?:https?://)?(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)+[A-Za-z]{2,}(?:/[^\s<]*)?)(?![A-Za-z0-9_-])#i';

    public const string BLOCKED_MESSAGE = 'Links are blocked for this account. Remove the link, or turn off "Block links" on the Accounts page.';

    /**
     * @param  array<array-key, string>  $texts
     */
    public static function containsAny(array $texts): bool
    {
        return preg_grep(self::PATTERN, $texts) !== [];
    }
}
