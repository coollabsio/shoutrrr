<?php

declare(strict_types=1);

namespace App\Services\Messaging;

use App\Enums\Platform;
use App\Models\Conversation;
use App\Models\DirectMessage;
use App\Support\ApiCursor;
use App\Support\ConversationView;
use App\Support\DirectMessageView;
use App\Support\ReplyMediaRules;
use Closure;
use Illuminate\Support\Facades\Context;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The input rules and response shapes for DM conversations over REST and MCP,
 * kept in one place so the two surfaces never disagree. Every method reads;
 * the caller must have the workspace in Context, and the list fails closed
 * without it.
 */
final readonly class ConversationResponses
{
    public const int DEFAULT_LIMIT = 25;

    /** The web inbox's reply box limit. */
    public const int MAX_TEXT_LENGTH = 1000;

    public function __construct(private MessageActions $actions) {}

    /**
     * @return array<string, list<mixed>>
     */
    public static function listRules(): array
    {
        return [
            'archived' => ['nullable', self::booleanFlag(...)],
            'account_id' => ['nullable', 'uuid'],
            'platform' => ['nullable', Rule::enum(Platform::class)],
            ...self::pageRules(),
        ];
    }

    /**
     * A query-string flag: true/false, 1/0 (or JSON booleans over MCP).
     * Laravel's `boolean` rule refuses the words "true" and "false", which
     * are what most HTTP clients send.
     */
    public static function booleanFlag(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_scalar($value) || filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === null) {
            $fail('The :attribute field must be true or false.');
        }
    }

    /**
     * @return array<string, list<mixed>>
     */
    public static function pageRules(): array
    {
        return [
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
            'cursor' => ['nullable', 'string'],
        ];
    }

    /**
     * What a DM to `$conversation` may carry. Media must be fresh uploads in
     * the workspace, within the platform's DM limit (none on Bluesky).
     *
     * @return array<string, list<mixed>>
     */
    public static function sendRules(Conversation $conversation, string $mediaAttribute = 'media_ids'): array
    {
        return [
            'text' => ['required_without:'.$mediaAttribute, 'nullable', 'string', 'max:'.self::MAX_TEXT_LENGTH],
            ...ReplyMediaRules::rules($conversation->workspace_id, $conversation->platform, ReplyMediaRules::KIND_DM, $mediaAttribute),
        ];
    }

    /**
     * One page of conversations, latest message first (keyset on
     * `last_message_at` then `id`). Without `archived`, archived conversations
     * are left out, as in the web inbox; with it, only archived ones are
     * listed. Conversations with no messages yet have no position in that
     * order and are left out.
     *
     * @param  array<string, mixed>  $input  validated input
     * @return array{data: list<array<string, mixed>>, next_cursor: string|null, has_more: bool}
     *
     * @throws ValidationException on a cursor this list did not issue
     */
    public function conversations(array $input): array
    {
        $workspaceId = Context::get('workspace_id');

        if (! is_string($workspaceId) || $workspaceId === '') {
            return ['data' => [], 'next_cursor' => null, 'has_more' => false];
        }

        $archived = filter_var($input['archived'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $page = Conversation::query()
            ->withoutGlobalScopes()
            ->where('workspace_id', $workspaceId)
            ->whereNotNull('last_message_at')
            ->when($archived, fn ($q) => $q->whereNotNull('archived_at'), fn ($q) => $q->whereNull('archived_at'))
            ->when($input['account_id'] ?? null, fn ($q, string $id) => $q->where('connected_account_id', $id))
            ->when($input['platform'] ?? null, fn ($q, string $platform) => $q->where('platform', $platform))
            ->with('account')
            ->orderByDesc('last_message_at')
            ->orderByDesc('id')
            ->cursorPaginate(self::limit($input), ['*'], 'cursor', self::cursor($input, ['last_message_at' => ApiCursor::TIMESTAMP, 'id' => ApiCursor::UUID]));

        // The next cursor is read off the models before they are reshaped, so
        // the keyset columns are still there.
        return [
            'data' => array_values(array_map(ConversationView::make(...), $page->items())),
            'next_cursor' => $page->nextCursor()?->encode(),
            'has_more' => $page->hasMorePages(),
        ];
    }

    /**
     * One page of a conversation's messages, oldest first within the page;
     * `next_cursor` walks back in time. Pure: nothing is marked read.
     *
     * @param  array<string, mixed>  $input  validated input
     * @return array{data: list<array<string, mixed>>, next_cursor: string|null, has_more: bool}
     *
     * @throws ValidationException on a cursor this list did not issue
     */
    public function messages(Conversation $conversation, array $input): array
    {
        $cursor = self::cursor($input, ['remote_created_at' => ApiCursor::NULLABLE_TIMESTAMP, 'id' => ApiCursor::UUID]);
        $page = $this->actions->messages($conversation, $cursor, self::limit($input));

        /** @var list<DirectMessage> $items */
        $items = array_values($page->items());

        return [
            'data' => array_map(DirectMessageView::make(...), array_reverse($items)),
            'next_cursor' => $page->nextCursor()?->encode(),
            'has_more' => $page->hasMorePages(),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private static function limit(array $input): int
    {
        return (int) ($input['limit'] ?? self::DEFAULT_LIMIT);
    }

    /**
     * The validated cursor for a list keyed on `$columns`.
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, ApiCursor::TIMESTAMP|ApiCursor::NULLABLE_TIMESTAMP|ApiCursor::UUID>  $columns
     *
     * @throws ValidationException on a cursor this list did not issue
     */
    private static function cursor(array $input, array $columns): ?string
    {
        $cursor = $input['cursor'] ?? null;

        return ApiCursor::check(is_string($cursor) ? $cursor : null, $columns);
    }
}
