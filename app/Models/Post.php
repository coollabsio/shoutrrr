<?php

declare(strict_types=1);

namespace App\Models;

use App\Concerns\HasWorkspaceScope;
use App\Enums\PostOrigin;
use App\Enums\PostStatus;
use Carbon\CarbonImmutable;
use Database\Factories\PostFactory;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Override;

/**
 * @property string $id
 * @property string $workspace_id
 * @property string|null $account_set_id
 * @property string $author_id
 * @property string $base_text
 * @property list<string> $segments
 * @property list<array{id: string, label: string, handles: array<string, string>}>|null $mentions
 * @property PostStatus $status
 * @property bool|null $auto_repost
 * @property CarbonImmutable|null $scheduled_at
 * @property CarbonImmutable|null $published_at
 * @property CarbonImmutable|null $deleted_at
 * @property CarbonImmutable $updated_at
 */
#[Fillable([
    'workspace_id',
    'account_set_id',
    'author_id',
    'base_text',
    'segments',
    'mentions',
    'status',
    'origin',
    'sync_pipeline_id',
    'source_post_id',
    'skip_sync',
    'external_media',
    'auto_repost',
    'scheduled_at',
    'published_at',
    'deleted_at',
])]
class Post extends Model
{
    /** @use HasFactory<PostFactory> */
    use HasFactory, HasUuids, HasWorkspaceScope;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'origin' => 'composer',
        'skip_sync' => false,
    ];

    #[Override]
    protected function casts(): array
    {
        return [
            'status' => PostStatus::class,
            'origin' => PostOrigin::class,
            'skip_sync' => 'boolean',
            'auto_repost' => 'boolean',
            'mentions' => 'array',
            'segments' => 'array',
            'external_media' => 'array',
            'scheduled_at' => 'datetime',
            'published_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Workspace, $this>
     */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /**
     * @return BelongsTo<AccountSet, $this>
     */
    public function accountSet(): BelongsTo
    {
        return $this->belongsTo(AccountSet::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    /**
     * @return HasMany<PostTarget, $this>
     */
    public function targets(): HasMany
    {
        return $this->hasMany(PostTarget::class);
    }

    /**
     * @return HasMany<PostMedia, $this>
     */
    public function media(): HasMany
    {
        return $this->hasMany(PostMedia::class)->orderBy('position');
    }

    /**
     * @return HasMany<PostShare, $this>
     */
    public function shares(): HasMany
    {
        return $this->hasMany(PostShare::class);
    }

    /**
     * Every reply across all of this post's per-platform targets — used to
     * count and filter engagement by post.
     *
     * @return HasManyThrough<PostTargetReply, PostTarget, $this>
     */
    public function replies(): HasManyThrough
    {
        return $this->hasManyThrough(PostTargetReply::class, PostTarget::class);
    }

    /**
     * @return BelongsTo<SyncPipeline, $this>
     */
    public function syncPipeline(): BelongsTo
    {
        return $this->belongsTo(SyncPipeline::class);
    }

    /**
     * @return BelongsTo<Post, $this>
     */
    public function sourcePost(): BelongsTo
    {
        return $this->belongsTo(Post::class, 'source_post_id');
    }

    /**
     * A note for the author when deleting this post leaves something on a
     * platform that has no API for deleting posts (see
     * Platform::supportsRemoteDelete()), or null when it is removed everywhere
     * it was sent. A draft handed to a TikTok inbox is not a live post, so it
     * gets its own note.
     */
    public function stillLiveNotice(): ?string
    {
        $leftBehind = $this->targets->filter(fn (PostTarget $target): bool => $target->remainsOnPlatformWhenDeleted());

        $livePlatforms = $leftBehind
            ->reject(fn (PostTarget $target): bool => $target->wentToTikTokInbox())
            ->map(fn (PostTarget $target): string => $target->platform->label())
            ->unique()
            ->values();

        $notes = [];

        if ($livePlatforms->isNotEmpty()) {
            $notes[] = "It is still live on {$livePlatforms->join(', ', ' and ')}, which can't delete posts through its API — delete it there directly.";
        }

        if ($leftBehind->contains(fn (PostTarget $target): bool => $target->wentToTikTokInbox())) {
            $notes[] = 'The draft sent to the TikTok inbox is not removed: delete it in the TikTok app, and the post too if it was published from there.';
        }

        return $notes === [] ? null : implode(' ', $notes);
    }

    /**
     * Flip the post to `publishing` only while its stored status still allows a
     * publish to start, so of two clicks, tabs or API calls only one sends it.
     * Returns whether this call did.
     */
    public function claimForPublishing(): bool
    {
        $refused = array_values(array_map(
            fn (PostStatus $status): string => $status->value,
            array_filter(PostStatus::cases(), fn (PostStatus $status): bool => ! $status->canStartPublishing()),
        ));

        $claimed = static::withoutGlobalScopes()
            ->whereKey($this->getKey())
            ->whereNotIn('status', $refused)
            ->update(['status' => PostStatus::Publishing->value]) === 1;

        if ($claimed) {
            $this->status = PostStatus::Publishing;
            $this->syncOriginalAttribute('status');
        }

        return $claimed;
    }

    /**
     * Schedule the post for $at, or make it a draft again when $at is null, only
     * while its stored status still allows that, so a publish that started since
     * the post was read is never pulled back. Returns whether this call did.
     */
    public function schedule(DateTimeInterface|string|null $at): bool
    {
        $schedulable = array_values(array_map(
            fn (PostStatus $status): string => $status->value,
            array_filter(PostStatus::cases(), fn (PostStatus $status): bool => $status->canBeScheduled()),
        ));
        $status = $at === null ? PostStatus::Draft : PostStatus::Scheduled;
        $stored = $at === null ? null : $this->fromDateTime($at);

        $scheduled = static::withoutGlobalScopes()
            ->whereKey($this->getKey())
            ->whereIn('status', $schedulable)
            ->update(['status' => $status->value, 'scheduled_at' => $stored, 'updated_at' => $this->freshTimestampString()]) === 1;

        if ($scheduled) {
            $this->forceFill(['status' => $status, 'scheduled_at' => $stored]);
            $this->syncOriginalAttributes(['status', 'scheduled_at']);
        }

        return $scheduled;
    }

    /**
     * Take this row's lock for the rest of the open transaction. It is a write,
     * because SQLite ignores lockForUpdate(). Make it the transaction's first
     * statement: on SQLite a read before a write can end in "database is locked".
     */
    public function lockRow(): void
    {
        static::withoutGlobalScopes()->whereKey($this->getKey())->toBase()->update(['updated_at' => DB::raw('updated_at')]);
    }

    /**
     * A short, single-line snippet of the post text for notifications and
     * lists. Collapses runs of whitespace and falls back to a placeholder for
     * media-only posts that carry no text.
     */
    public function excerpt(int $limit = 80): string
    {
        $text = trim((string) preg_replace('/\s+/', ' ', $this->base_text));

        return $text === '' ? 'Media post' : Str::limit($text, $limit);
    }
}
