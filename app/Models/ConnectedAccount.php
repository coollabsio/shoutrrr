<?php

declare(strict_types=1);

namespace App\Models;

use App\Concerns\HasWorkspaceScope;
use App\Enums\ConnectedAccountStatus;
use App\Enums\MetricsStatus;
use App\Enums\Platform;
use App\Events\ConnectedAccountNeedsAttention;
use App\Notifications\AccountNeedsAttentionNotification;
use Carbon\CarbonImmutable;
use Database\Factories\ConnectedAccountFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Notification;
use Override;

/**
 * @property string $id
 * @property string $workspace_id
 * @property Platform $platform
 * @property string $handle
 * @property string|null $display_name
 * @property string|null $avatar_url
 * @property string $remote_account_id
 * @property string $auth_method
 * @property string|null $connected_by_user_id
 * @property ConnectedAccountStatus $status
 * @property CarbonImmutable|null $disabled_at
 * @property array<string, mixed>|null $capabilities
 * @property CarbonImmutable|null $token_expires_at
 * @property CarbonImmutable|null $refresh_token_expires_at
 * @property CarbonImmutable|null $last_refreshed_at
 * @property CarbonImmutable|null $refresh_failed_at
 * @property string|null $refresh_failure_reason
 * @property CarbonImmutable|null $reconnect_reminded_at
 * @property CarbonImmutable|null $server_refused_since
 * @property CarbonImmutable|null $metrics_captured_at
 * @property MetricsStatus|null $metrics_status
 * @property CarbonImmutable|null $engagement_rate_limited_until
 * @property CarbonImmutable|null $messaging_rate_limited_until
 */
#[Fillable([
    'workspace_id',
    'platform',
    'handle',
    'display_name',
    'avatar_url',
    'remote_account_id',
    'auth_method',
    'connected_by_user_id',
    'status',
    'disabled_at',
    'capabilities',
    'token_expires_at',
    'refresh_token_expires_at',
    'last_refreshed_at',
    'refresh_failed_at',
    'refresh_failure_reason',
    'reconnect_reminded_at',
    'server_refused_since',
    'metrics_captured_at',
    'metrics_status',
    'engagement_rate_limited_until',
    'messaging_rate_limited_until',
])]
class ConnectedAccount extends Model
{
    /** @use HasFactory<ConnectedAccountFactory> */
    use HasFactory, HasUuids, HasWorkspaceScope;

    protected static function booted(): void
    {
        static::updated(function (ConnectedAccount $account): void {
            if (! $account->wasChanged('status') || $account->status !== ConnectedAccountStatus::NeedsAttention) {
                return;
            }

            // A copy, because inside a transaction the event waits for the commit and the
            // caller can change its model meanwhile.
            ConnectedAccountNeedsAttention::dispatch($account->withoutRelations());

            Notification::send(
                $account->attentionRecipients(),
                new AccountNeedsAttentionNotification($account, $account->workspace_id),
            );
        });
    }

    /**
     * The people told when this account needs them to act: the owner of its
     * workspace and whoever connected it.
     *
     * @return EloquentCollection<int, User>
     */
    public function attentionRecipients(): EloquentCollection
    {
        $workspace = Workspace::query()->find($this->workspace_id);
        $recipientIds = array_unique(array_filter([
            $workspace?->owner_id,
            $this->connected_by_user_id,
        ]));

        return User::query()->whereKey($recipientIds)->get();
    }

    /**
     * X subscription tiers that unlock Premium limits (longer posts and video).
     * A tier outside this list — or an absent one — is treated as free.
     *
     * @var list<string>
     */
    private const array X_PREMIUM_TIERS = ['basic', 'premium', 'premium_plus'];

    /**
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'platform' => Platform::class,
            'status' => ConnectedAccountStatus::class,
            'disabled_at' => 'immutable_datetime',
            'capabilities' => 'array',
            'token_expires_at' => 'immutable_datetime',
            'refresh_token_expires_at' => 'immutable_datetime',
            'last_refreshed_at' => 'immutable_datetime',
            'refresh_failed_at' => 'immutable_datetime',
            'reconnect_reminded_at' => 'immutable_datetime',
            'server_refused_since' => 'immutable_datetime',
            'metrics_captured_at' => 'immutable_datetime',
            'metrics_status' => MetricsStatus::class,
            'engagement_rate_limited_until' => 'immutable_datetime',
            'messaging_rate_limited_until' => 'immutable_datetime',
        ];
    }

    /**
     * The column is a varchar(255). Postgres and MySQL refuse a longer value, and the
     * account would never be flagged, so a long platform error is cut here.
     *
     * @return Attribute<string|null, string|null>
     */
    protected function refreshFailureReason(): Attribute
    {
        return Attribute::set(static fn (?string $reason): ?string => $reason === null ? null : mb_strimwidth($reason, 0, 250, '...'));
    }

    public function maxTextLength(): int
    {
        if ($this->platform === Platform::X && $this->xSubscriptionTier() === null) {
            return Platform::X->maxLength();
        }

        return (int) ($this->capabilities['max_text_length'] ?? $this->platform->maxLength());
    }

    public function maxVideoDurationSeconds(): int
    {
        if ($this->platform !== Platform::X) {
            return $this->platform->maxVideoDurationSeconds();
        }

        // Do not trust the legacy x_premium flag: only a subscription tier read
        // from X is allowed to unlock the longer upload path.
        if ($this->xSubscriptionTier() === null) {
            return Platform::X->maxVideoDurationSeconds();
        }

        $value = $this->capabilities['max_video_duration_seconds'] ?? null;
        if (is_int($value) && $value > 0) {
            return $value;
        }

        return Platform::X->maxVideoDurationSeconds($this->hasXPremium());
    }

    public function hasXPremium(): bool
    {
        return in_array($this->xSubscriptionTier(), self::X_PREMIUM_TIERS, true);
    }

    public function xSubscriptionTier(): ?string
    {
        if ($this->platform !== Platform::X) {
            return null;
        }

        $capabilities = $this->capabilities ?? [];

        if (! array_key_exists('x_subscription_tier', $capabilities)) {
            return null;
        }

        $tier = (string) $capabilities['x_subscription_tier'];

        return in_array($tier, self::X_PREMIUM_TIERS, true)
            ? $tier
            : 'free';
    }

    public function xSubscriptionLabel(): ?string
    {
        return match ($this->xSubscriptionTier()) {
            'basic' => 'X Premium Basic',
            'premium' => 'X Premium',
            'premium_plus' => 'X Premium+',
            'free' => 'Free',
            default => null,
        };
    }

    public function xSubscriptionCheckedAt(): ?string
    {
        if ($this->platform !== Platform::X) {
            return null;
        }

        $value = $this->capabilities['x_subscription_checked_at'] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    public function isDisabled(): bool
    {
        return $this->disabled_at !== null;
    }

    /**
     * Whether this account's credentials can read replies for the engagement
     * inbox. Only LinkedIn is capability-gated: reading member comments needs the
     * restricted `r_member_social_feed` scope, recorded at connect. Accounts
     * connected before that grant (null capability) — or whose grant lacked it —
     * are skipped so we don't hammer LinkedIn with calls that 403.
     */
    public function canFetchEngagement(): bool
    {
        if ($this->platform !== Platform::LinkedIn) {
            return true;
        }

        return (bool) ($this->capabilities['linkedin_engagement'] ?? false);
    }

    /**
     * Whether this account can receive direct messages in the unified inbox.
     * Gated on both platform support and a per-account capability recorded at
     * connect time (a DM-scoped grant, mirroring the LinkedIn engagement gate).
     * Bluesky DMs need an app-password session: OAuth grants carry no chat scope.
     */
    public function canReceiveDirectMessages(): bool
    {
        return $this->platform->supportsDirectMessages()
            && ! ($this->platform === Platform::Bluesky && $this->auth_method === 'oauth')
            && (bool) ($this->capabilities['dm_enabled'] ?? false);
    }

    /**
     * Per-account auto-repost config: stored capabilities merged over config defaults.
     *
     * @return array{enabled: bool, min_delay_hours: int, max_delay_hours: int, plateau_streak: int, min_percentile: float}
     */
    public function autoRepostConfig(): array
    {
        $defaults = (array) config('repost.defaults');
        $stored = (array) ($this->capabilities['auto_repost'] ?? []);

        return [
            'enabled' => (bool) ($stored['enabled'] ?? false),
            'min_delay_hours' => (int) ($stored['min_delay_hours'] ?? $defaults['min_delay_hours']),
            'max_delay_hours' => (int) ($stored['max_delay_hours'] ?? $defaults['max_delay_hours']),
            'plateau_streak' => (int) ($stored['plateau_streak'] ?? $defaults['plateau_streak']),
            'min_percentile' => (float) ($stored['min_percentile'] ?? $defaults['min_percentile']),
        ];
    }

    public function autoRepostEnabled(): bool
    {
        return $this->platform->supportsRepost()
            && (bool) ($this->capabilities['auto_repost']['enabled'] ?? false);
    }

    /**
     * Whether this account is a LinkedIn Page (Organization) rather than a
     * personal member profile. Encoded in `capabilities` (matching the Meta
     * `page_id` precedent) so no new column or enum case is needed.
     */
    public function isLinkedInOrganization(): bool
    {
        return $this->platform === Platform::LinkedIn
            && ($this->capabilities['linkedin_account_type'] ?? 'person') === 'organization';
    }

    /**
     * The LinkedIn author/actor URN for this account: an organization URN for a
     * Page, otherwise a person URN. Single source of truth for the publish and
     * engagement connectors — never rebuild these URNs inline.
     */
    public function linkedInAuthorUrn(): string
    {
        $prefix = $this->isLinkedInOrganization() ? 'urn:li:organization:' : 'urn:li:person:';

        return $prefix.$this->remote_account_id;
    }

    /**
     * @param  Builder<ConnectedAccount>  $query
     */
    public function scopeEnabled(Builder $query): void
    {
        $query->whereNull('disabled_at');
    }

    /**
     * @return BelongsTo<Workspace, $this>
     */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function connectedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'connected_by_user_id');
    }

    /**
     * @return HasOne<ConnectedAccountSecret, $this>
     */
    public function secret(): HasOne
    {
        return $this->hasOne(ConnectedAccountSecret::class, 'connected_account_id');
    }

    /**
     * @return HasOne<ConnectedAccountNativeWatch, $this>
     */
    public function nativeWatch(): HasOne
    {
        return $this->hasOne(ConnectedAccountNativeWatch::class, 'connected_account_id');
    }

    /** @return HasMany<AccountMetric, $this> */
    public function metrics(): HasMany
    {
        return $this->hasMany(AccountMetric::class, 'connected_account_id');
    }
}
