<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\Platform;
use App\Models\PostMedia;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * What media a comment reply or a direct message may carry: fresh uploads in
 * the same workspace that nothing owns yet, within the platform's limits.
 *
 * `rules()` is the request-time check, so the web and API reject bad ids with
 * a 422 before anything is sent. `resolve()` repeats it for callers that skip a
 * form request (services, MCP) and returns the media in the order given.
 */
final class ReplyMediaRules
{
    public const string KIND_REPLY = 'reply';

    public const string KIND_DM = 'dm';

    /**
     * @param  'reply'|'dm'  $kind
     * @return array<string, list<mixed>>
     */
    public static function rules(string $workspaceId, Platform $platform, string $kind = self::KIND_REPLY, string $attribute = 'media'): array
    {
        return [
            $attribute => ['sometimes', 'array', 'max:'.self::maxFor($platform, $kind)],
            $attribute.'.*' => [
                'uuid',
                Rule::exists('post_media', 'id')
                    ->where('workspace_id', $workspaceId)
                    ->whereNull('post_id')
                    ->whereNull('direct_message_id')
                    ->whereNull('post_target_reply_id'),
            ],
        ];
    }

    /**
     * How many attachments one reply or DM may carry. Zero where the platform
     * rejects media there outright: `maxMedia()` is the composer's per-post
     * limit and says nothing about comments, so LinkedIn/Meta/Threads would
     * otherwise accept an attachment here and fail only at the connector.
     *
     * @param  'reply'|'dm'  $kind
     */
    public static function maxFor(Platform $platform, string $kind = self::KIND_REPLY): int
    {
        if ($kind === self::KIND_DM) {
            return $platform->maxDirectMessageMedia();
        }

        return $platform->supportsReplyMedia() ? $platform->maxMedia() : 0;
    }

    /**
     * Load the media for a reply or DM, in the order the ids were given.
     *
     * @param  list<string>  $ids
     * @param  'reply'|'dm'  $kind
     * @return Collection<int, PostMedia>
     *
     * @throws ValidationException when an id is unknown, in another workspace,
     *                             already attached, or not allowed on the platform
     */
    public static function resolve(string $workspaceId, Platform $platform, array $ids, string $kind = self::KIND_REPLY, string $attribute = 'media'): Collection
    {
        $ids = array_values(array_unique($ids));

        if ($ids === []) {
            return collect();
        }

        $max = self::maxFor($platform, $kind);
        $where = $kind === self::KIND_DM ? 'direct messages' : 'comment replies';

        if ($max === 0) {
            throw ValidationException::withMessages([
                $attribute => "{$platform->label()} {$where} cannot include media.",
            ]);
        }

        if (count($ids) > $max) {
            throw ValidationException::withMessages([
                $attribute => "{$platform->label()} {$where} can include at most {$max} attachment(s).",
            ]);
        }

        $rows = PostMedia::query()
            ->withoutGlobalScopes()
            ->where('workspace_id', $workspaceId)
            ->whereIn('id', array_filter($ids, Str::isUuid(...)))
            ->get()
            ->keyBy('id');

        $errors = [];

        foreach ($ids as $index => $id) {
            $row = $rows->get($id);

            if (! $row instanceof PostMedia) {
                $errors["{$attribute}.{$index}"] = 'This media was not found in the workspace.';
            } elseif ($row->post_id !== null || $row->direct_message_id !== null || $row->post_target_reply_id !== null) {
                $errors["{$attribute}.{$index}"] = 'This media is already attached to a post, reply or message. Upload it again.';
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $media = collect($ids)->map(fn (string $id): PostMedia => $rows->get($id))->values();

        // X and Bluesky keep only the first video and drop everything else.
        if ($media->count() > 1 && ! $platform->combinesVideoAndImages() && $media->contains(fn (PostMedia $item): bool => $item->isVideo())) {
            throw ValidationException::withMessages([
                $attribute => "{$platform->label()} {$where} cannot combine a video with other media.",
            ]);
        }

        return $media;
    }
}
