<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * A test send or a resend that can't happen in the webhook's current state.
 * The message is safe to show the user.
 */
final class WebhookActionRefused extends RuntimeException
{
    public static function turnedOff(): self
    {
        return new self('This webhook is turned off. Turn it on first.');
    }

    public static function alreadyWaiting(): self
    {
        return new self('This delivery is already waiting to be sent.');
    }

    public static function testAlreadyWaiting(): self
    {
        return new self('A test is already waiting to be sent.');
    }
}
