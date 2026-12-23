<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Concerns;

use App\Support\InstanceSettings;
use Laravel\Mcp\Request;

/**
 * For analytics tools: hidden while the instance-wide metrics switch is off,
 * mirroring the `metrics.enabled` middleware on the REST routes.
 */
trait RequiresMetrics
{
    public function shouldRegister(Request $request): bool
    {
        return app(InstanceSettings::class)->metricsEnabled();
    }
}
