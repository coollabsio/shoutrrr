<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Concerns;

use App\Enums\McpAccess;
use Laravel\Mcp\Request;

/**
 * For tools that change workspace data: hidden from read-only connections.
 * Each tool also calls requireWriteAccess() in handle() as a second guard.
 *
 * @mixin WorkspaceTool
 */
trait WritesWorkspace
{
    public function shouldRegister(Request $request): bool
    {
        return $this->access($request) === McpAccess::Full;
    }
}
