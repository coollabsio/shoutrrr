<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ErrorKind;
use App\Enums\MetricsStatus;
use App\Enums\Platform;
use App\Enums\PostFormat;
use App\Enums\PostTargetStatus;
use App\Support\Links;
use Carbon\CarbonImmutable;
use Database\Factories\PostTargetFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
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
 * @property list<array{handle: string, id: string|null}>|null $tagged_users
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
 * @property int $shares
 * @property int $saves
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
    'tagged_users',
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
    'shares',
    'saves',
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

    public function takesFirstComment(): bool
    {
        return $this->format !== PostFormat::Story && $this->platform->supportsFirstComment();
    }

    public const array COUNTS = ['likes', 'comments', 'reposts', 'shares', 'saves'];

    public function takesFirstComment(): bool
    {
        return $this->format !== PostFormat::Story && $this->platform->supportsFirstComment();
    }

    public function engagement(): int
    {
        return array_sum(array_map(fn (string $count): int => (int) $this->getAttribute($count), self::COUNTS));
    }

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
            'tagged_users' => 'array',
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
            'shares' => 'integer',
            'saves' => 'integer',
            'impressions' => 'integer',
            'metrics_captured_at' => 'immutable_datetime',
            'metrics_status' => MetricsStatus::class,
            'metrics_unchanged_streak' => 'integer',
            'reply_fetched_at' => 'immutable_datetime',
            'reply_fetch_empty_streak' => 'integer',
        ];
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

    /** @return HasMany<PostMediaPlacement, $this> */
    public function placements(): HasMany
    {
        return $this->hasMany(PostMediaPlacement::class, 'post_target_id')->orderBy('position');
    }

    public function hasBlockedLink(): bool
    {
        return $this->status !== PostTargetStatus::Published
            && $this->account?->block_links
            && Links::containsAny($this->sections);
    }
}
