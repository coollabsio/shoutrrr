<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Concerns;

use App\Enums\IdempotencyDisposition;
use App\Enums\WebhookDeliveryStatus;
use App\Exceptions\WebhookActionRefused;
use App\Http\Middleware\IdempotentRequests;
use App\Models\WebhookDelivery;
use App\Services\Webhooks\WebhookDispatcher;
use Closure;
use Illuminate\Http\Request;

/**
 * What a test send and a resend have in common over REST: a refusal is 409, and
 * the Idempotency-Key is kept only once a send was queued, so a request that
 * sent nothing can be repeated with the same key.
 */
trait HandlesWebhookSends
{
    /**
     * @param  Closure(): WebhookDelivery  $send
     */
    private function queueSend(Request $request, Closure $send): WebhookDelivery
    {
        $request->attributes->set(IdempotentRequests::DISPOSITION, IdempotencyDisposition::Release);

        try {
            $delivery = $send();
        } catch (WebhookActionRefused $e) {
            abort(409, $e->getMessage());
        }

        $notQueued = $delivery->status === WebhookDeliveryStatus::Failed && $delivery->error === WebhookDispatcher::ERROR_NOT_QUEUED;

        if (! $notQueued) {
            $request->attributes->set(IdempotentRequests::DISPOSITION, IdempotencyDisposition::Store);
        }

        return $delivery;
    }
}
