<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Concerns;

use App\Enums\McpAccess;
use App\Support\InstanceSettings;
use Laravel\Mcp\Request;

/**
 * For DM write tools: hidden while messages are off and from read-only
 * connections. Each tool also calls requireWriteAccess() in handle().
 *
 * @mixin WorkspaceTool
 */
trait WritesMessages
{
    public function shouldRegister(Request $request): bool
    {
        return app(InstanceSettings::class)->messagesEnabled()
            && $this->access($request) === McpAccess::Full;
    }
}
