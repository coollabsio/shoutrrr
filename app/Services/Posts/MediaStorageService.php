<?php

declare(strict_types=1);

namespace App\Services\Posts;

use App\Enums\Platform;
use App\Models\PostMedia;
use App\Support\FileStorage;
use App\Support\SafeImageFetcher;
use App\Support\SafeVideoFetcher;
use App\Support\VideoProbe;
use Illuminate\Http\File;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class MediaStorageService
{
    public function __construct(
        private readonly SafeImageFetcher $fetcher,
        private readonly SafeVideoFetcher $videoFetcher,
        private readonly VideoProbe $probe,
    ) {}

    /**
     * Store an uploaded image on the configured disk and create an orphan PostMedia row.
     */
    public function store(string $workspaceId, UploadedFile $file, ?string $altText = null): PostMedia
    {
        $disk = FileStorage::diskName();
        $path = $file->store('media/'.$workspaceId, $disk);

        $dimensions = @getimagesize($file->getRealPath()) ?: [null, null];

        return PostMedia::create([
            'workspace_id' => $workspaceId,
            'post_id' => null,
            'disk' => $disk,
            'path' => $path,
            'kind' => 'image',
            'mime' => (string) $file->getMimeType(),
            'size_bytes' => $file->getSize(),
            'width' => $dimensions[0] ?? null,
            'height' => $dimensions[1] ?? null,
            'alt_text' => $altText,
            'position' => 0,
        ]);
    }

    /**
     * Download an image from a public URL (SSRF-guarded) and store it as an orphan
     * PostMedia row, mirroring store().
     *
     * @throws RuntimeException if the URL is blocked or the response is not a valid image.
     */
    public function storeFromUrl(string $workspaceId, string $url, ?string $altText = null): PostMedia
    {
        $image = $this->fetcher->fetch($url);

        return $this->storeImageBytes($workspaceId, $image['bytes'], $image['mime'], $altText);
    }

    /**
     * Presigned direct-to-storage upload target. The key is generated server-side,
     * never trusted from the client, and its extension fixes which register step
     * may claim it.
     *
     * @return array{key: string, url: string, headers: array<string, string>}
     */
    public function uploadTarget(string $workspaceId, string $kind = 'video'): array
    {
        $key = 'tmp/media/'.$workspaceId.'/'.Str::uuid().'.'.($kind === 'video' ? 'mp4' : 'img');

        return ['key' => $key, ...FileStorage::temporaryVideoUploadUrl($key, now()->addMinutes(15))];
    }

    /**
     * Confirm a presigned video upload: check the key, the size ceiling and the MP4
     * container, then move it to permanent storage as an orphan PostMedia row.
     * Direct-to-storage means PHP never saw the bytes, so these checks are the only
     * server-side guard on what gets stored.
     *
     * @param  array<string, mixed>  $validated
     * @param  array<string, mixed>  $logContext  Identifies the owner in rejection logs.
     */
    public function storeUploadedVideo(array $validated, string $workspaceId, array $logContext = []): PostMedia
    {
        $key = (string) $validated['key'];
        $disk = FileStorage::diskName();
        $size = $this->claimUpload($key, $workspaceId, 'mp4', Platform::maxVideoBytesCeiling(), 'Video exceeds the maximum allowed size.', $logContext);

        if (! $this->looksLikeMp4($disk, $key)) {
            Storage::disk($disk)->delete($key);
            Log::warning('Rejected non-MP4 video upload', $logContext);
            abort(422, 'Uploaded file is not a valid MP4 video.');
        }

        $final = 'media/'.$workspaceId.'/'.Str::uuid().'.mp4';
        Storage::disk($disk)->move($key, $final);

        return PostMedia::create([
            'workspace_id' => $workspaceId,
            'post_id' => null,
            'disk' => $disk,
            'path' => $final,
            'kind' => 'video',
            'mime' => 'video/mp4',
            'size_bytes' => $size,
            'width' => (int) $validated['width'],
            'height' => (int) $validated['height'],
            'duration_seconds' => (int) $validated['duration_seconds'],
            'alt_text' => $validated['alt_text'] ?? null,
            'position' => 0,
        ]);
    }

    /**
     * Confirm a presigned image upload with the same checks a URL download gets.
     *
     * @param  array<string, mixed>  $logContext
     */
    public function storeUploadedImage(string $key, string $workspaceId, ?string $altText = null, array $logContext = []): PostMedia
    {
        $disk = FileStorage::diskName();
        $this->claimUpload($key, $workspaceId, 'img', SafeImageFetcher::MAX_BYTES, 'Image exceeds the 8 MiB limit.', $logContext);
        $bytes = (string) Storage::disk($disk)->get($key);
        Storage::disk($disk)->delete($key);

        try {
            $mime = SafeImageFetcher::imageMime($bytes);
        } catch (RuntimeException $e) {
            Log::warning('Rejected non-image upload', $logContext);
            abort(422, $e->getMessage());
        }

        return $this->storeImageBytes($workspaceId, $bytes, $mime, $altText);
    }

    /**
     * Check a client-supplied key is exactly `tmp/media/{workspaceId}/{uuid}.{extension}`
     * (no other workspace, no traversal), that the object exists and is within the
     * size cap. Returns its size; aborts 422 otherwise.
     *
     * @param  array<string, mixed>  $logContext
     */
    private function claimUpload(string $key, string $workspaceId, string $extension, int $maxBytes, string $tooLarge, array $logContext): int
    {
        $prefix = 'tmp/media/'.$workspaceId.'/';

        if (! str_starts_with($key, $prefix)) {
            Log::warning('Rejected upload key outside workspace prefix', ['workspace_id' => $workspaceId, 'key' => $key]);
            abort(422, 'Invalid upload key.');
        }

        if (! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\.'.$extension.'$/i', substr($key, strlen($prefix)))) {
            Log::warning('Rejected malformed upload key', ['workspace_id' => $workspaceId, 'key' => $key]);
            abort(422, 'Invalid upload key.');
        }

        $disk = FileStorage::diskName();
        abort_unless(Storage::disk($disk)->exists($key), 422, 'Upload not found.');

        $size = (int) Storage::disk($disk)->size($key);

        if ($size > $maxBytes) {
            Storage::disk($disk)->delete($key);
            Log::warning('Rejected oversize upload', [...$logContext, 'size' => $size]);
            abort(422, $tooLarge);
        }

        return $size;
    }

    /**
     * ISO-BMFF `ftyp` box (the MP4/MOV container signature) at offset 4. One ranged
     * read, no ffprobe.
     */
    private function looksLikeMp4(string $disk, string $key): bool
    {
        $stream = Storage::disk($disk)->readStream($key);

        if ($stream === null) {
            return false;
        }

        $head = (string) fread($stream, 12);
        fclose($stream);

        return substr($head, 4, 4) === 'ftyp';
    }

    private function storeImageBytes(string $workspaceId, string $bytes, string $mime, ?string $altText): PostMedia
    {
        $extension = match ($mime) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
            default => 'bin',
        };

        $disk = FileStorage::diskName();
        $path = 'media/'.$workspaceId.'/'.Str::uuid()->toString().'.'.$extension;
        FileStorage::disk($disk)->put($path, $bytes);

        $dimensions = @getimagesizefromstring($bytes) ?: [null, null];

        return PostMedia::create([
            'workspace_id' => $workspaceId,
            'post_id' => null,
            'disk' => $disk,
            'path' => $path,
            'kind' => 'image',
            'mime' => $mime,
            'size_bytes' => strlen($bytes),
            'width' => $dimensions[0] ?? null,
            'height' => $dimensions[1] ?? null,
            'alt_text' => $altText,
            'position' => 0,
        ]);
    }

    /**
     * Download an MP4 from a public URL (SSRF-guarded, streamed to a temp file)
     * and store it as an orphan video PostMedia row. A video without a readable
     * duration is rejected: it would bypass every platform's duration check.
     *
     * @throws RuntimeException if the download fails or the file is not a probeable MP4.
     */
    public function storeVideoFromUrl(string $workspaceId, string $url, ?string $altText = null): PostMedia
    {
        $temp = tempnam(sys_get_temp_dir(), 'video');
        if ($temp === false) {
            throw new RuntimeException('Could not create a temp file for the video.');
        }

        try {
            $this->videoFetcher->fetchToFile($url, $temp);

            $meta = $this->probe->probe($temp);
            if ($meta === null) {
                throw new RuntimeException('The video has no readable duration.');
            }

            $disk = FileStorage::diskName();
            $path = FileStorage::disk($disk)->putFileAs('media/'.$workspaceId, new File($temp), Str::uuid()->toString().'.mp4');
            if ($path === false) {
                throw new RuntimeException('Could not store the video.');
            }

            return PostMedia::create([
                'workspace_id' => $workspaceId,
                'post_id' => null,
                'disk' => $disk,
                'path' => $path,
                'kind' => 'video',
                'mime' => 'video/mp4',
                'size_bytes' => (int) filesize($temp),
                'width' => $meta['width'],
                'height' => $meta['height'],
                'duration_seconds' => $meta['duration_seconds'],
                'alt_text' => $altText,
                'position' => 0,
            ]);
        } finally {
            @unlink($temp);
        }
    }

    /**
     * Store a beautified image: the composed image becomes the post's media,
     * the original source is retained for non-destructive re-editing.
     *
     * @param  array<string, mixed>  $settings
     */
    public function storeBeautified(string $workspaceId, UploadedFile $composed, UploadedFile $source, array $settings, ?string $altText = null): PostMedia
    {
        $disk = FileStorage::diskName();
        $path = $composed->store('media/'.$workspaceId, $disk);
        $sourcePath = $source->store('media/'.$workspaceId, $disk);

        $dimensions = @getimagesize($composed->getRealPath()) ?: [null, null];

        return PostMedia::create([
            'workspace_id' => $workspaceId,
            'post_id' => null,
            'disk' => $disk,
            'path' => $path,
            'kind' => 'image',
            'source_disk' => $disk,
            'source_path' => $sourcePath,
            'edit_settings' => $settings,
            'mime' => (string) $composed->getMimeType(),
            'size_bytes' => $composed->getSize(),
            'width' => $dimensions[0] ?? null,
            'height' => $dimensions[1] ?? null,
            'alt_text' => $altText,
            'position' => 0,
        ]);
    }

    /**
     * Replace the composed file + settings of an existing beautified media, keeping its source.
     *
     * @param  array<string, mixed>  $settings
     */
    public function replaceBeautified(PostMedia $media, UploadedFile $composed, array $settings, ?string $altText = null): PostMedia
    {
        // Store the new file and commit the row before deleting the old file, so a
        // failed store never leaves the row pointing at a now-missing path.
        $oldPath = $media->path;
        $path = $composed->store('media/'.$media->workspace_id, $media->disk);
        $dimensions = @getimagesize($composed->getRealPath()) ?: [null, null];

        $media->update([
            'path' => $path,
            'edit_settings' => $settings,
            'mime' => (string) $composed->getMimeType(),
            'size_bytes' => $composed->getSize(),
            'width' => $dimensions[0] ?? null,
            'height' => $dimensions[1] ?? null,
            'alt_text' => $altText,
        ]);

        if ($oldPath !== $path) {
            FileStorage::disk($media->disk)->delete($oldPath);
        }

        return $media->refresh();
    }
}
