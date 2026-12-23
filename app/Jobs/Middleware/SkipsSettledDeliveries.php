<?php

declare(strict_types=1);

namespace App\Jobs\Middleware;

use App\Enums\WebhookDeliveryStatus;
use App\Jobs\DeliverWebhook;
use App\Models\WebhookDelivery;
use Closure;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * Ends a webhook job that has nothing left to do. It must be the outermost
 * middleware: a job that returns normally through ThrottlesExceptions clears
 * the receiver's failure count, and a held job never reaches handle(), so
 * neither check can live there.
 */
class SkipsSettledDeliveries
{
    public function handle(DeliverWebhook $job, Closure $next): mixed
    {
        $delivery = WebhookDelivery::withoutGlobalScopes()
            ->with(['webhook' => fn (Relation $webhook) => $webhook->withoutGlobalScopes()])
            ->whereKey($job->delivery->getKey())
            ->first();

        // Deleted, settled, or resent since under a newer run_id.
        if ($delivery === null
            || $delivery->status !== WebhookDeliveryStatus::Pending
            || $delivery->run_id !== $job->runId) {
            return null;
        }

        // Switching off fails every pending row, so this one was created while that happened.
        if (! $delivery->webhook->isEnabled()) {
            $job->giveUp(WebhookDelivery::ERROR_TURNED_OFF);

            return null;
        }

        if (! $job->manual && now()->greaterThan($job->deadline())) {
            $job->giveUp('Gave up after 3 days.');

            return null;
        }

        $job->delivery = $delivery;

        return $next($job);
    }
}
