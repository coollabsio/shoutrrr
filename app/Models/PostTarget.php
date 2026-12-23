<?php

declare(strict_types=1);

namespace App\Models;

use App\Casts\TikTokPostOptionsCast;
use App\Dto\Post\TikTokPostOptions;
use App\Enums\ErrorKind;
use App\Enums\MetricsStatus;
use App\Enums\Platform;
use App\Enums\PostFormat;
use App\Enums\PostTargetStatus;
use Carbon\CarbonImmutable;
use Database\Factories\PostTargetFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Arr;
use Override;

/**
 * @property string $id
 * @property string $post_id
 * @property string $connected_account_id
 * @property Platform $platform
 * @property list<string> $sections
 * @property list<string>|null $segment_breaks
 * @property list<int>|null $section_sources
 * @property array{text?: string|null, media_ids?: list<string>}|null $content_override
 * @property bool $auto_split
 * @property PostFormat $format
 * @property TikTokPostOptions|null $tiktok_options
 * @property PostTargetStatus $status
 * @property string|null $remote_id
 * @property list<string>|null $remote_ids
 * @property ErrorKind|null $error_kind
 * @property string|null $error_message
 * @property int $attempts
 * @property CarbonImmutable|null $next_attempt_at
 * @property string|null $idempotency_key
 * @property CarbonImmutable|null $posted_at
 * @property CarbonImmutable|null $reposted_at
 * @property string|null $repost_remote_id
 * @property array<string, mixed>|null $media_upload_state
 * @property int $likes
 * @property int $comments
 * @property int $reposts
 * @property int|null $impressions
 * @property CarbonImmutable|null $metrics_captured_at
 * @property MetricsStatus|null $metrics_status
 * @property int $metrics_unchanged_streak
 * @property CarbonImmutable|null $reply_fetched_at
 * @property int $reply_fetch_empty_streak
 */
#[Fillable([
    'post_id',
    'connected_account_id',
    'platform',
    'sections',
    'segment_breaks',
    'section_sources',
    'content_override',
    'auto_split',
    'format',
    'tiktok_options',
    'status',
    'remote_id',
    'remote_ids',
    'error_kind',
    'error_message',
    'attempts',
    'next_attempt_at',
    'idempotency_key',
    'posted_at',
    'reposted_at',
    'repost_remote_id',
    'media_upload_state',
    'likes',
    'comments',
    'reposts',
    'impressions',
    'metrics_captured_at',
    'metrics_status',
    'metrics_unchanged_streak',
    'reply_fetched_at',
    'reply_fetch_empty_streak',
])]
class PostTarget extends Model
{
    /** @use HasFactory<PostTargetFactory> */
    use HasFactory, HasUuids;

    /**
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'platform' => Platform::class,
            'status' => PostTargetStatus::class,
            'sections' => 'array',
            'segment_breaks' => 'array',
            'section_sources' => 'array',
            'content_override' => 'array',
            'auto_split' => 'boolean',
            'format' => PostFormat::class,
            'tiktok_options' => TikTokPostOptionsCast::class,
            'remote_ids' => 'array',
            'media_upload_state' => 'array',
            'error_kind' => ErrorKind::class,
            'attempts' => 'integer',
            'next_attempt_at' => 'immutable_datetime',
            'posted_at' => 'immutable_datetime',
            'reposted_at' => 'immutable_datetime',
            'likes' => 'integer',
            'comments' => 'integer',
            'reposts' => 'integer',
            'impressions' => 'integer',
            'metrics_captured_at' => 'immutable_datetime',
            'metrics_status' => MetricsStatus::class,
            'metrics_unchanged_streak' => 'integer',
            'reply_fetched_at' => 'immutable_datetime',
            'reply_fetch_empty_streak' => 'integer',
        ];
    }

    /**
     * Put the target back in line for a publish job, clearing its last error. What
     * was already sent (remote ids), the upload state and the attempt count stay:
     * a half-published thread resumes from them instead of posting twice.
     *
     * @return array<string, mixed> the stored values it replaced, for undoReset()
     */
    public function resetForPublish(): array
    {
        $before = Arr::only($this->getRawOriginal(), ['status', 'error_kind', 'error_message', 'next_attempt_at']);

        $this->forceFill([
            'status' => PostTargetStatus::Pending,
            'error_kind' => null,
            'error_message' => null,
            'next_attempt_at' => null,
        ])->save();

        return $before;
    }

    /**
     * Reset a failed or skipped target to `pending` for a retry, only while its
     * stored row is still as this model read it, so that of two retries only one
     * sends it. Returns the stored values it replaced, for undoReset(), or null
     * when another retry or a job got to the target first.
     *
     * @return array<string, mixed>|null
     */
    public function claimForRetry(): ?array
    {
        $before = Arr::only($this->getRawOriginal(), ['status', 'error_kind', 'error_message', 'next_attempt_at']);
        $retryable = array_values(array_map(
            fn (PostTargetStatus $status): string => $status->value,
            array_filter(PostTargetStatus::cases(), fn (PostTargetStatus $status): bool => $status->isRetryable()),
        ));
        $reset = [
            'status' => PostTargetStatus::Pending->value,
            'error_kind' => null,
            'error_message' => null,
            'next_attempt_at' => null,
        ];

        $claimed = static::query()
            ->whereKey($this->getKey())
            ->whereIn('status', $retryable)
            ->where('status', $before['status'] ?? null)
            ->where('attempts', $this->getRawOriginal('attempts'))
            ->toBase()
            ->update($reset) === 1;

        if (! $claimed) {
            return null;
        }

        $this->forceFill($reset)->syncOriginalAttributes(array_keys($reset));

        return $before;
    }

    /**
     * Put back what resetForPublish() replaced (or, for a target that was pending
     * all along, the given stored values), unless a job or a person has changed the
     * target since. Returns whether it did.
     *
     * @param  array<string, mixed>  $before
     */
    public function undoReset(array $before): bool
    {
        return static::query()
            ->whereKey($this->getKey())
            ->where('status', PostTargetStatus::Pending)
            ->where('attempts', $this->attempts)
            ->toBase()
            ->update($before) === 1;
    }

    /**
     * @return BelongsTo<Post, $this>
     */
    public function post(): BelongsTo
    {
        return $this->belongsTo(Post::class);
    }

    /**
     * @return BelongsTo<ConnectedAccount, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(ConnectedAccount::class, 'connected_account_id');
    }

    /**
     * @return HasMany<PostTargetAttempt, $this>
     */
    public function attemptLogs(): HasMany
    {
        return $this->hasMany(PostTargetAttempt::class, 'post_target_id');
    }

    /** @return HasMany<PostTargetMetric, $this> */
    public function metrics(): HasMany
    {
        return $this->hasMany(PostTargetMetric::class, 'post_target_id')->orderBy('captured_at');
    }

    /** @return HasMany<PostTargetReply, $this> */
    public function replies(): HasMany
    {
        return $this->hasMany(PostTargetReply::class, 'post_target_id');
    }

    /**
     * Whether this target reached a platform that can't delete posts through
     * its API, so deleting the post here leaves what was sent on the platform.
     */
    public function remainsOnPlatformWhenDeleted(): bool
    {
        return ($this->remote_id !== null || ($this->remote_ids ?? []) !== [])
            && ! $this->platform->supportsRemoteDelete();
    }

    /**
     * Whether this target was handed to the creator's TikTok inbox as a draft
     * for them to finish, rather than posted.
     */
    public function wentToTikTokInbox(): bool
    {
        return $this->platform === Platform::TikTok
            && $this->tiktok_options instanceof TikTokPostOptions
            && ! $this->tiktok_options->isDirectPost();
    }

    /** @return HasMany<PostMediaPlacement, $this> */
    public function placements(): HasMany
    {
        return $this->hasMany(PostMediaPlacement::class, 'post_target_id')->orderBy('position');
    }
}
