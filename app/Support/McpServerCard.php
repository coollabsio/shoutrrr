<?php

declare(strict_types=1);

namespace App\Support;

use Laravel\Mcp\Enums\ProtocolVersion;

/**
 * Public, visitor-independent MCP discovery documents (server card and AI catalog).
 */
final class McpServerCard
{
    /**
     * @return array<string, mixed>
     */
    public static function card(): array
    {
        return [
            '$schema' => 'https://static.modelcontextprotocol.io/schemas/v1/server-card.schema.json',
            'name' => 'com.shoutrrr/shoutrrr',
            'version' => (string) (config('app.version') ?: '0.0.0-dev'),
            'title' => 'Shoutrrr',
            'description' => 'Draft, schedule and publish social posts; read analytics, comments and DMs.',
            'websiteUrl' => 'https://shoutrrr.com',
            'repository' => [
                'source' => 'github',
                'url' => 'https://github.com/coollabsio/shoutrrr',
            ],
            'icons' => [
                ['src' => asset('favicon.svg'), 'mimeType' => 'image/svg+xml'],
            ],
            'remotes' => [
                [
                    'type' => 'streamable-http',
                    'url' => url('/mcp'),
                    'supportedProtocolVersions' => ProtocolVersion::serverSupported(),
                ],
            ],
        ];
    }

    /**
     * @return array{specVersion: string, entries: list<array{identifier: string, type: string, url: string}>}
     */
    public static function catalog(): array
    {
        return [
            'specVersion' => '1.0',
            'entries' => [[
                'identifier' => 'urn:air:'.request()->getHost().':mcp:shoutrrr',
                'type' => 'application/mcp-server-card+json',
                'url' => url('/mcp/server-card'),
            ]],
        ];
    }
}
