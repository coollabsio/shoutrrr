<?php

declare(strict_types=1);

namespace App\Mcp\Support;

/**
 * Returned from an `idempotent()` closure for an error that must be stored and
 * replayed like a success (a send that may have landed), instead of releasing
 * the key as a plain error Response does.
 */
final readonly class StoredToolError
{
    public function __construct(public string $message) {}
}
