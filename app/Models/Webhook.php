<?php

declare(strict_types=1);

namespace App\Models;

use App\Concerns\HasWorkspaceScope;
use App\Concerns\HidesQueryValues;
use App\Enums\WebhookDisabledReason;
use Database\Factories\WebhookFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One signed-webhook endpoint a workspace has registered.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string|null $created_by_user_id
 * @property string $name
 * @property string $url
 * @property list<string> $events
 * @property string $secret
 * @property string|null $previous_secret
 * @property Carbon|null $previous_secret_expires_at
 * @property Carbon|null $disabled_at
 * @property WebhookDisabledReason|null $disabled_reason
 * @property Carbon|null $first_failed_at
 * @property Carbon|null $last_delivered_at
 */
#[Fillable([
    'workspace_id',
    'created_by_user_id',
    'name',
    'url',
    'events',
    'secret',
    'previous_secret',
    'previous_secret_expires_at',
    'disabled_at',
    'disabled_reason',
    'first_failed_at',
    'last_delivered_at',
])]
#[Hidden(['secret', 'previous_secret'])]
class Webhook extends Model
{
    /** @use HasFactory<WebhookFactory> */
    use HasFactory;

    use HasUuids;
    use HasWorkspaceScope;
    use HidesQueryValues;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'events' => 'array',
            'secret' => 'encrypted',
            'previous_secret' => 'encrypted',
            'previous_secret_expires_at' => 'datetime',
            'disabled_at' => 'datetime',
            'disabled_reason' => WebhookDisabledReason::class,
            'first_failed_at' => 'datetime',
            'last_delivered_at' => 'datetime',
        ];
    }

    public function isEnabled(): bool
    {
        return $this->disabled_at === null;
    }

    /**
     * The secrets a delivery is signed with: the current one, plus the previous
     * one until its grace period ends.
     *
     * @return list<string>
     */
    public function signingSecrets(): array
    {
        $secrets = [$this->secret];

        if ($this->previous_secret !== null
            && $this->previous_secret_expires_at !== null
            && $this->previous_secret_expires_at->isFuture()) {
            $secrets[] = $this->previous_secret;
        }

        return $secrets;
    }

    /**
     * @return BelongsTo<Workspace, $this>
     */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /**
     * @return HasMany<WebhookDelivery, $this>
     */
    public function deliveries(): HasMany
    {
        return $this->hasMany(WebhookDelivery::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
