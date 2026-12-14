<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\WebhookDelivery;

/**
 * One delivery and the result of its latest attempt, as the settings page, the
 * REST API and MCP show it. Lists leave out what was sent and answered.
 */
final class WebhookDeliveryView
{
    /**
     * @return array{id: string, webhook_id: string, event: string, status: string, attempts: int, response_status: ?int, error: ?string, duration_ms: ?int, next_attempt_at: ?string, delivered_at: ?string, created_at: ?string, body?: array<string, mixed>, response_excerpt?: ?string}
     */
    public static function make(WebhookDelivery $delivery, bool $withBody = false): array
    {
        $view = [
            'id' => $delivery->id,
            'webhook_id' => $delivery->webhook_id,
            'event' => $delivery->event->value,
            'status' => $delivery->status->value,
            'attempts' => $delivery->attempts,
            'response_status' => $delivery->response_code,
            'error' => $delivery->error,
            'duration_ms' => $delivery->duration_ms,
            'next_attempt_at' => $delivery->next_attempt_at?->toIso8601String(),
            'delivered_at' => $delivery->delivered_at?->toIso8601String(),
            'created_at' => $delivery->created_at?->toIso8601String(),
        ];

        if (! $withBody) {
            return $view;
        }

        return [
            ...$view,
            'body' => json_decode($delivery->body, true, flags: JSON_THROW_ON_ERROR),
            'response_excerpt' => $delivery->response_excerpt,
        ];
    }
}
