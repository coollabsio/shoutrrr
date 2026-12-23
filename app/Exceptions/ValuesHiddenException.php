<?php

declare(strict_types=1);

namespace App\Exceptions;

use PDOException;

/**
 * Stands in for the database driver's own exception, whose message may quote
 * the row it refused. It keeps the error codes, which other code looks at.
 */
final class ValuesHiddenException extends PDOException
{
    public function __construct(string $message, PDOException $original)
    {
        parent::__construct($message);

        // An SQLSTATE is a string, which the constructor of PHP's exceptions doesn't take.
        $this->code = $original->getCode();
        $this->errorInfo = $original->errorInfo === null ? null : [...array_slice($original->errorInfo, 0, 2), null];
    }
}
