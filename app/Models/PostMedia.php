<?php

declare(strict_types=1);

namespace App\Models;

use App\Concerns\HasWorkspaceScope;
use App\Services\Media\DerivedMedia;
use App\Services\Posts\PostNotEditableException;
use App\Support\FileStorage;
use Database\Factories\PostMediaFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * @property string $id
 * @property string $workspace_id
 * @property string|null $post_id
 * @property string|null $direct_message_id
 * @property string|null $post_target_reply_id
 * @property string $disk
 * @property string $path
 * @property string $mime
 * @property int $size_bytes
 * @property int|null $width
 * @property int|null $height
 * @property string|null $alt_text
 * @property int $position
 * @property string $kind
 * @property int|null $duration_seconds
 * @property string|null $source_disk
 * @property string|null $source_path
 * @property array<string, mixed>|null $edit_settings
 */
#[Fillable([
    'workspace_id',
    'post_id',
    'direct_message_id',
    'post_target_reply_id',
    'disk',
    'path',
    'mime',
    'size_bytes',
    'width',
    'height',
    'alt_text',
    'position',
    'kind',
    'duration_seconds',
    'source_disk',
    'source_path',
    'edit_settings',
])]
class PostMedia extends Model
{
    /** @use HasFactory<PostMediaFactory> */
    use HasFactory, HasUuids, HasWorkspaceScope;

    protected $table = 'post_media';

    /**
     * In-memory default so a row freshly created without an explicit kind still
     * serializes as an image (Eloquent does not hydrate DB defaults after create).
     *
     * @var array<string, mixed>
     */
    protected $attributes = ['kind' => 'image'];

    /**
     * Delete the backing file(s) when the row is removed, so storage doesn't
     * accumulate orphans. Covers both the composed file and a retained source.
     */
    protected static function booted(): void
    {
        static::deleting(function (PostMedia $media): void {
            FileStorage::disk($media->disk)->delete($media->path);

            // Publish-time format conversions (JPEG for Meta, MP4 for GIFs) live
            // beside the original and would otherwise be left behind.
            FileStorage::disk($media->disk)->delete(DerivedMedia::pathsFor($media));

            if ($media->source_path !== null) {
                FileStorage::disk($media->source_disk ?? $media->disk)->delete($media->source_path);
            }
        });
    }

    /**
     * @return BelongsTo<Workspace, $this>
     */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /**
     * @return BelongsTo<Post, $this>
     */
    public function post(): BelongsTo
    {
        return $this->belongsTo(Post::class);
    }

    /**
     * The outgoing comment reply this attachment was sent with.
     *
     * @return BelongsTo<PostTargetReply, $this>
     */
    public function reply(): BelongsTo
    {
        return $this->belongsTo(PostTargetReply::class, 'post_target_reply_id');
    }

    /** Why media is kept when it moved to another post after the caller checked it. */
    public const string CHANGED_REFUSAL = 'This media was just attached to another post. Check it and try again.';

    /**
     * Delete this media unless it may no longer be removed, deciding under a
     * lock: its post first, the lock a publish claim waits on, then the media
     * row, which a reply or message claims. The caller has authorized removal
     * for $expectedPostId (null for an unattached upload); media that has
     * moved since is kept.
     *
     * @return string|null why the media was kept, or null once it is gone
     */
    public function removeUnlessRefused(?string $expectedPostId): ?string
    {
        return DB::transaction(function () use ($expectedPostId): ?string {
            if ($expectedPostId !== null) {
                Post::withoutGlobalScopes()->whereKey($expectedPostId)->toBase()->update(['updated_at' => DB::raw('updated_at')]);
            }
            static::withoutGlobalScopes()->whereKey($this->getKey())->toBase()->update(['updated_at' => DB::raw('updated_at')]);

            $media = static::withoutGlobalScopes()->whereKey($this->getKey())->first();
            if ($media === null) {
                return null;
            }

            if ($media->post_id !== $expectedPostId) {
                return self::CHANGED_REFUSAL;
            }

            $refusal = $media->removalRefusal();
            if ($refusal === null) {
                $media->delete();
            }

            return $refusal;
        });
    }

    /**
     * Why this media can't be removed, or null when it can: it went out with a
     * reply or message, or belongs to a post that is publishing or was sent.
     */
    private function removalRefusal(): ?string
    {
        if ($this->post_target_reply_id !== null || $this->direct_message_id !== null) {
            return 'This media was sent with a reply or message and can no longer be removed.';
        }

        $post = $this->post_id === null ? null : Post::withoutGlobalScopes()->find($this->post_id);

        return $post !== null && ! $post->status->isEditable() ? PostNotEditableException::MESSAGE : null;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['edit_settings' => 'array'];
    }

    public function url(): string
    {
        return $this->resolveUrl($this->disk, $this->path);
    }

    public function source_url(): ?string
    {
        if ($this->source_path === null) {
            return null;
        }

        return $this->resolveUrl($this->source_disk ?? $this->disk, $this->source_path);
    }

    /**
     * Resolve a browser-loadable URL for a stored file. Public-visibility disks
     * (images) get a permanent public URL; private disks (videos live on the
     * default disk — local-serve in dev, a private S3 bucket in production) need
     * a signed, expiring URL, otherwise the serve route / bucket rejects a
     * direct GET with 403.
     */
    private function resolveUrl(string $disk, string $path): string
    {
        return FileStorage::url($path, $disk);
    }

    /**
     * `edit_url` / `source_edit_url` are same-origin proxy URLs the canvas
     * editors fetch instead of the display URLs, whose storage origin may omit
     * CORS headers. `source_edit_url` is null when no pre-edit source is kept.
     *
     * @return array{id: string, url: string, mime: string, kind: string, duration_seconds: int|null, alt_text: string|null, position: int, edit_settings: array<string, mixed>|null, source_url: string|null, edit_url: string, source_edit_url: string|null}
     */
    public function toView(): array
    {
        return [
            'id' => $this->id,
            'url' => $this->url(),
            'mime' => $this->mime,
            'kind' => $this->kind,
            'duration_seconds' => $this->duration_seconds,
            'alt_text' => $this->alt_text,
            'position' => $this->position,
            'edit_settings' => $this->edit_settings,
            'source_url' => $this->source_url(),
            'edit_url' => route('media.raw', $this),
            'source_edit_url' => $this->source_path === null
                ? null
                : route('media.raw', ['media' => $this, 'variant' => 'source']),
        ];
    }

    public function isVideo(): bool
    {
        return $this->kind === 'video';
    }

    /**
     * Whether this image is attach-only rather than editable. The raster
     * beautifier would flatten an animation to a single frame, so animated media
     * must never open the editor. Animation isn't visible from the mime alone —
     * the GIF browser stores a "GIF" as the larger `image/webp` variant, the same
     * mime the beautifier emits — so a WebP is treated as editable only when it is
     * a beautifier output (it carries edit_settings). GIFs are always animated.
     * Mirrors the client's isAttachOnlyImage() (resources/js/lib/compose/media-rules.ts).
     */
    public function isAttachOnlyImage(): bool
    {
        if ($this->mime === 'image/gif') {
            return true;
        }

        return $this->mime === 'image/webp' && $this->edit_settings === null;
    }
}
