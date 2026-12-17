<?php

declare(strict_types=1);

return [
    // Total seconds one delivery may take, from 1 to 10. Short on purpose: the same workers publish posts.
    // The worker is killed when the whole job, DNS lookup included, passes 20 seconds (DeliverWebhook::$timeout),
    // so 10 leaves room for a slow resolver.
    'timeout' => max(1, min(10, (int) env('WEBHOOKS_TIMEOUT', 5))),

    // Self-hosters only: allow private addresses and plain HTTP (for example n8n on the same server).
    'allow_private_networks' => filter_var(env('WEBHOOKS_ALLOW_PRIVATE_NETWORKS', false), FILTER_VALIDATE_BOOL),

    // Worker seconds per minute that webhook sends may use, for the whole instance and for one webhook.
    'seconds_per_minute' => (int) env('WEBHOOKS_SECONDS_PER_MINUTE', 30),
    'seconds_per_minute_per_webhook' => 10,

    'max_per_workspace' => 10,

    'retention_days' => 30,

    // Wait before each retry, in minutes.
    'retry_minutes' => [1, 5, 30, 120, 360, 720, 1440],
];
