<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Concerns;

use App\Enums\McpAccess;
use App\Support\InstanceSettings;
use Laravel\Mcp\Request;

/**
 * For comment write tools: hidden while engagement is off and from read-only
 * connections. Each tool also calls requireWriteAccess() in handle().
 *
 * @mixin WorkspaceTool
 */
trait WritesEngagement
{
    public function shouldRegister(Request $request): bool
    {
        return app(InstanceSettings::class)->engagementEnabled()
            && $this->access($request) === McpAccess::Full;
    }
}
