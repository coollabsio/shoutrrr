<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Webhook;

/**
 * One webhook as the settings page, the REST API and MCP show it. It never
 * includes the signing secret.
 */
final class WebhookView
{
    /**
     * @return array{id: string, name: string, url: string, events: list<string>, enabled: bool, status: 'working'|'failing'|'off', disabled_reason: ?string, disabled_at: ?string, failing_since: ?string, last_delivered_at: ?string, created_by: array{name: string, is_member: bool}|null, created_at: ?string}
     */
    public static function make(Webhook $webhook): array
    {
        $creator = $webhook->creator;

        return [
            'id' => $webhook->id,
            'name' => $webhook->name,
            'url' => $webhook->url,
            'events' => $webhook->events,
            'enabled' => $webhook->isEnabled(),
            'status' => match (true) {
                ! $webhook->isEnabled() => 'off',
                $webhook->first_failed_at !== null => 'failing',
                default => 'working',
            },
            'disabled_reason' => $webhook->disabled_reason?->value,
            'disabled_at' => $webhook->disabled_at?->toIso8601String(),
            'failing_since' => $webhook->first_failed_at?->toIso8601String(),
            'last_delivered_at' => $webhook->last_delivered_at?->toIso8601String(),
            'created_by' => $creator === null ? null : [
                'name' => $creator->name,
                'is_member' => $creator->workspaceMemberships->contains('workspace_id', $webhook->workspace_id),
            ],
            'created_at' => $webhook->created_at?->toIso8601String(),
        ];
    }
}
