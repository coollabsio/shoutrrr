<?php

declare(strict_types=1);

namespace App\Services\Engagement;

use App\Enums\Platform;
use App\Enums\SendStatus;
use App\Models\PostTargetReply;
use App\Support\CommentThreadView;
use App\Support\CommentView;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The input rules and response shapes for comment threads over REST and MCP,
 * kept in one place so the two surfaces never disagree. Every method reads;
 * the caller must have the workspace in Context (the list and read-all rely
 * on the HasWorkspaceScope global scope).
 */
final readonly class CommentResponses
{
    public const int DEFAULT_LIMIT = 25;

    public const array STATUSES = ['unread', 'read', 'archived', 'all'];

    public function __construct(private CommentInbox $inbox) {}

    /**
     * @return array<string, list<mixed>>
     */
    public static function filterRules(bool $paginated = false): array
    {
        return [
            // Validated here: CommentInbox::filter() quietly falls back to the
            // default view on an unknown status.
            'status' => ['nullable', 'string', Rule::in(self::STATUSES)],
            'account_id' => ['nullable', 'uuid'],
            'post_id' => ['nullable', 'uuid'],
            'platform' => ['nullable', Rule::enum(Platform::class)],
            ...($paginated ? [
                'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
                'cursor' => ['nullable', 'string'],
            ] : []),
        ];
    }

    /**
     * Map validated API input onto CommentInbox's filter keys.
     *
     * @param  array<string, mixed>  $input
     * @return array{account: string|null, platform: string|null, post: string|null, status: string|null}
     */
    public static function filters(array $input): array
    {
        return [
            'account' => self::stringOrNull($input['account_id'] ?? null),
            'platform' => self::stringOrNull($input['platform'] ?? null),
            'post' => self::stringOrNull($input['post_id'] ?? null),
            'status' => self::stringOrNull($input['status'] ?? null),
        ];
    }

    /**
     * One page of threads, newest activity first. The inbox paginates by page
     * number, so the cursor is an opaque encoding of the next page.
     *
     * @param  array<string, mixed>  $input  validated input
     * @return array{data: list<array<string, mixed>>, next_cursor: string|null, has_more: bool}
     *
     * @throws ValidationException on a cursor this API did not issue
     */
    public function threads(array $input): array
    {
        $page = self::decodeCursor(self::stringOrNull($input['cursor'] ?? null));
        $limit = (int) ($input['limit'] ?? self::DEFAULT_LIMIT);
        $paginator = $this->inbox->threads(self::filters($input), $page, $limit);

        /** @var list<array{reply: PostTargetReply, conversation_key: string, reply_count: int, unread_count: int}> $groups */
        $groups = array_values($paginator->items());
        $bases = $this->baseComments($groups);
        $responded = $this->respondedConversations($groups);

        $data = array_map(function (array $group) use ($bases, $responded): array {
            $latest = $group['reply'];
            $key = self::groupKey($latest);

            return CommentThreadView::make($bases[$key] ?? $latest, [
                'latest' => $latest,
                'comment_count' => $group['reply_count'],
                'unread_count' => $group['unread_count'],
                'responded' => isset($responded[$key]),
            ]);
        }, $groups);

        $hasMore = $paginator->hasMorePages();

        return [
            'data' => $data,
            'next_cursor' => $hasMore ? base64_encode((string) ($page + 1)) : null,
            'has_more' => $hasMore,
        ];
    }

    /**
     * The whole thread `$comment` belongs to, oldest first. Pure: nothing is
     * marked read.
     *
     * @return array{post_excerpt: string|null, comments: list<array<string, mixed>>}
     */
    public function thread(PostTargetReply $comment): array
    {
        $conversation = EloquentCollection::make($this->inbox->thread($comment)->all())->load('media');

        return [
            'post_excerpt' => $comment->target?->post?->excerpt(),
            'comments' => array_values($conversation
                ->map(fn (PostTargetReply $reply): array => CommentView::make($reply))
                ->all()),
        ];
    }

    /**
     * @throws ValidationException
     */
    public static function decodeCursor(?string $cursor): int
    {
        if ($cursor === null || $cursor === '') {
            return 1;
        }

        $decoded = base64_decode($cursor, true);

        if ($decoded === false || preg_match('/^[1-9]\d{0,8}$/', $decoded) !== 1) {
            throw ValidationException::withMessages(['cursor' => 'The cursor is not valid. Use the next_cursor from a previous page.']);
        }

        return (int) $decoded;
    }

    /**
     * The incoming comment that opened each conversation, keyed like
     * groupKey(). A conversation whose opener is gone falls back to its latest
     * comment, which the thread endpoint accepts just the same.
     *
     * @param  list<array{reply: PostTargetReply}>  $groups
     * @return array<string, PostTargetReply>
     */
    private function baseComments(array $groups): array
    {
        if ($groups === []) {
            return [];
        }

        return PostTargetReply::query()
            ->with(['target.post', 'target.account'])
            ->where('is_ours', false)
            ->where(function ($query) use ($groups): void {
                foreach ($groups as $group) {
                    $query->orWhere(fn ($q) => $q
                        ->where('post_target_id', $group['reply']->post_target_id)
                        ->where('remote_reply_id', $group['reply']->conversationRemoteIdForChild()));
                }
            })
            ->get()
            ->keyBy(fn (PostTargetReply $reply): string => $reply->post_target_id.':'.$reply->remote_reply_id)
            ->all();
    }

    /**
     * Conversations we have replied in: any reply of ours that did not fail.
     *
     * @param  list<array{reply: PostTargetReply}>  $groups
     * @return array<string, true>
     */
    private function respondedConversations(array $groups): array
    {
        if ($groups === []) {
            return [];
        }

        $replies = PostTargetReply::query()
            ->where('is_ours', true)
            ->where(fn ($q) => $q->whereNull('send_status')->orWhere('send_status', '!=', SendStatus::Failed->value))
            ->where(function ($query) use ($groups): void {
                foreach ($groups as $group) {
                    $query->orWhere(fn ($q) => $q
                        ->where('post_target_id', $group['reply']->post_target_id)
                        ->where('conversation_remote_id', $group['reply']->conversationRemoteIdForChild()));
                }
            })
            ->get(['post_target_id', 'conversation_remote_id']);

        $responded = [];

        foreach ($replies as $reply) {
            $responded[$reply->post_target_id.':'.$reply->conversation_remote_id] = true;
        }

        return $responded;
    }

    private static function groupKey(PostTargetReply $reply): string
    {
        return $reply->post_target_id.':'.$reply->conversationRemoteIdForChild();
    }

    private static function stringOrNull(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
