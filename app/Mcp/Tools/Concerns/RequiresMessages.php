<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Concerns;

use App\Support\InstanceSettings;
use Laravel\Mcp\Request;

/**
 * For DM read tools: hidden while the instance-wide messages switch is off,
 * mirroring the `messages.enabled` middleware on the REST routes.
 */
trait RequiresMessages
{
    public function shouldRegister(Request $request): bool
    {
        return app(InstanceSettings::class)->messagesEnabled();
    }
}
