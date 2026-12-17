<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What an MCP connection may do in its bound workspace, chosen by the user on
 * the OAuth consent screen.
 */
enum McpAccess: string
{
    case Full = 'full';
    case ReadOnly = 'read_only';

    public function label(): string
    {
        return match ($this) {
            self::Full => 'Full access (draft, schedule, publish)',
            self::ReadOnly => 'Read-only',
        };
    }
}
