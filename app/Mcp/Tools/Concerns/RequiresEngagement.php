<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Concerns;

use App\Support\InstanceSettings;
use Laravel\Mcp\Request;

/**
 * For comment read tools: hidden while the instance-wide engagement switch is
 * off, mirroring the `engagement.enabled` middleware on the REST routes.
 */
trait RequiresEngagement
{
    public function shouldRegister(Request $request): bool
    {
        return app(InstanceSettings::class)->engagementEnabled();
    }
}
