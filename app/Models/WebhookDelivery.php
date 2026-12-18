<?php

declare(strict_types=1);

namespace App\Models;

use App\Concerns\HasWorkspaceScope;
use App\Concerns\HidesQueryValues;
use App\Enums\WebhookDeliveryStatus;
use App\Enums\WebhookEvent;
use App\Services\Webhooks\WebhookDispatcher;
use Database\Factories\WebhookDeliveryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One event bound for one webhook, holding the exact bytes sent and the result
 * of its latest attempt.
 *
 * @property string $id
 * @property string $webhook_id
 * @property string $workspace_id
 * @property string $run_id
 * @property WebhookEvent $event
 * @property string $body
 * @property WebhookDeliveryStatus $status
 * @property int $attempts
 * @property int|null $response_code
 * @property string|null $response_excerpt
 * @property string|null $error
 * @property int|null $duration_ms
 * @property Carbon|null $next_attempt_at
 * @property Carbon|null $delivered_at
 */
#[Fillable([
    'webhook_id',
    'workspace_id',
    'run_id',
    'event',
    'body',
    'status',
    'attempts',
    'response_code',
    'response_excerpt',
    'error',
    'duration_ms',
    'next_attempt_at',
    'delivered_at',
])]
class WebhookDelivery extends Model
{
    /** @use HasFactory<WebhookDeliveryFactory> */
    use HasFactory;

    use HasUuids;
    use HasWorkspaceScope;
    use HidesQueryValues;

    /** The error of a delivery dropped because its webhook was off. */
    public const string ERROR_TURNED_OFF = 'The webhook was turned off.';

    /** The error of a delivery left pending after its queue job can no longer exist. */
    public const string ERROR_LOST = 'The queue lost this delivery.';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'event' => WebhookEvent::class,
            'status' => WebhookDeliveryStatus::class,
            'attempts' => 'integer',
            'response_code' => 'integer',
            'duration_ms' => 'integer',
            'next_attempt_at' => 'datetime',
            'delivered_at' => 'datetime',
        ];
    }

    /**
     * Whether the queue turned this delivery away, so nothing was sent.
     */
    public function wasNotQueued(): bool
    {
        return $this->status === WebhookDeliveryStatus::Failed && $this->error === WebhookDispatcher::ERROR_NOT_QUEUED;
    }

    /**
     * @return BelongsTo<Webhook, $this>
     */
    public function webhook(): BelongsTo
    {
        return $this->belongsTo(Webhook::class);
    }
}
