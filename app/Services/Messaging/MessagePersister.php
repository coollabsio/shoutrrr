<?php

declare(strict_types=1);

namespace App\Services\Messaging;

use App\Dto\Messaging\FetchedConversation;
use App\Dto\Messaging\FetchedMessage;
use App\Enums\MessageDirection;
use App\Events\DirectMessageReceived;
use App\Models\ConnectedAccount;
use App\Models\Conversation;
use App\Models\DirectMessage;
use App\Support\StorableValue;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class MessagePersister
{
    /**
     * The fetched conversations' `last_synced_at` moves only once every message here
     * is stored. It is the point the next X poll asks for messages after, and for
     * every platform the clock MessageFetchCadence polls by. A run that fails part
     * way leaves it where it was, so the account stays due and the next poll fetches
     * again what this one missed; messages already stored match by remote id.
     *
     * A conversation or message the database refuses (a data error, which every run
     * would repeat) is skipped and logged instead, so it cannot hold back the rest.
     *
     * @param  list<FetchedConversation>  $conversations
     * @param  CarbonInterface|null  $fetchedAt  when the platform was asked; a message sent after it is not in $conversations
     * @return int number of newly inserted inbound messages
     */
    public function persist(ConnectedAccount $account, array $conversations, ?CarbonInterface $fetchedAt = null): int
    {
        $fetchedAt ??= Date::now();
        $insertedInbound = 0;
        $synced = [];

        foreach ($conversations as $fetched) {
            $conversation = $this->storeConversation($account, $fetched);

            if ($conversation === null) {
                continue;
            }

            $synced[] = $conversation->id;

            // Only a finished import writes the preview, so a conversation without one is
            // still on its first, even if another worker, or a run that died, created it.
            $isNew = $conversation->last_message_preview === null;
            $received = [];

            try {
                foreach ($fetched->messages as $message) {
                    $row = $this->storeMessage($account, $conversation, $message, $fetchedAt);

                    if ($row !== null && $row->wasRecentlyCreated && $message->direction === MessageDirection::Inbound) {
                        $insertedInbound++;
                        $received[] = $row;
                    }
                }

                $this->rollup($conversation);
            } finally {
                // The next run already knows these messages, so whatever happens, this is the
                // only chance to announce them. A fault here must not replace the first one.
                rescue(function () use ($received, $isNew): void {
                    foreach ($received as $row) {
                        DirectMessageReceived::dispatch($row, $isNew);
                    }
                });
            }
        }

        if ($synced !== []) {
            Conversation::withoutGlobalScopes()->whereKey($synced)->update(['last_synced_at' => $fetchedAt]);
        }

        return $insertedInbound;
    }

    /**
     * @return Conversation|null null when the database refused the conversation's data
     */
    private function storeConversation(ConnectedAccount $account, FetchedConversation $fetched): ?Conversation
    {
        $existing = Conversation::withoutGlobalScopes()
            ->where('connected_account_id', $account->id)
            ->where('remote_conversation_id', $fetched->remoteConversationId)
            ->first();

        try {
            // A conversation whose poll only surfaced outbound events (e.g. an X
            // re-poll right after we sent a reply) resolves the counterpart to
            // null. Don't let that wipe out the counterpart identity we already
            // stored from an earlier inbound message — only overwrite when the
            // freshly fetched value is non-null.
            return Conversation::withoutGlobalScopes()->withSavepointIfNeeded(fn (): Conversation => Conversation::withoutGlobalScopes()->updateOrCreate(
                [
                    'connected_account_id' => $account->id,
                    'remote_conversation_id' => $fetched->remoteConversationId,
                ],
                [
                    'workspace_id' => $account->workspace_id,
                    'platform' => $account->platform,
                    'counterpart_handle' => StorableValue::string($fetched->counterpartHandle) ?? $existing?->counterpart_handle,
                    'counterpart_name' => StorableValue::string($fetched->counterpartName) ?? $existing?->counterpart_name,
                    'counterpart_avatar_url' => StorableValue::url($fetched->counterpartAvatarUrl) ?? $existing?->counterpart_avatar_url,
                    'counterpart_remote_id' => $fetched->counterpartRemoteId ?? $existing?->counterpart_remote_id,
                    'messaging_window_expires_at' => $fetched->messagingWindowExpiresAt,
                ]
            ));
        } catch (QueryException $e) {
            $this->skipped($e, $account, ['remote_conversation_id' => $fetched->remoteConversationId]);

            return null;
        }
    }

    /**
     * A stored message keeps its date: a replaced one would otherwise move to each
     * new fetch time and count as unread again. Each write runs in a savepoint when
     * a transaction is open, so a refused row does not abort it on Postgres.
     *
     * @return DirectMessage|null null when the database refused the message's data
     */
    private function storeMessage(ConnectedAccount $account, Conversation $conversation, FetchedMessage $message, CarbonInterface $fetchedAt): ?DirectMessage
    {
        $values = [
            'workspace_id' => $account->workspace_id,
            'direction' => $message->direction,
            'author_remote_id' => $message->authorRemoteId,
            'text' => StorableValue::text($message->text),
            'is_ours' => $message->direction === MessageDirection::Outbound,
            // Only overwrite attachments when the fetch actually parsed
            // some. No connector does yet, so writing the empty list
            // unconditionally would wipe the attachments we recorded for
            // a message we sent ourselves — the next sync returns that
            // same remote id and matches this lookup.
            ...($message->attachments === [] ? [] : ['attachments' => $message->attachments]),
        ];

        try {
            return DirectMessage::withoutGlobalScopes()->withSavepointIfNeeded(function () use ($conversation, $message, $fetchedAt, $values): DirectMessage {
                $row = DirectMessage::withoutGlobalScopes()->firstOrCreate(
                    [
                        'conversation_id' => $conversation->id,
                        'remote_message_id' => $message->remoteMessageId,
                    ],
                    [...$values, 'remote_created_at' => StorableValue::timestamp($message->remoteCreatedAt, $fetchedAt)],
                );

                if (! $row->wasRecentlyCreated) {
                    $row->fill($values)->save();
                }

                return $row;
            });
        } catch (QueryException $e) {
            $this->skipped($e, $account, ['conversation_id' => $conversation->id, 'remote_message_id' => $message->remoteMessageId]);

            return null;
        }
    }

    /**
     * Rethrows anything but a data error. Not report(): the exception's message
     * quotes the row, message text included.
     *
     * @param  array<string, string>  $ids
     */
    private function skipped(QueryException $e, ConnectedAccount $account, array $ids): void
    {
        if (! StorableValue::isRefusedData($e)) {
            throw $e;
        }

        Log::warning('messages.fetch.skipped', [
            'platform' => $account->platform->value,
            'account_id' => $account->id,
            ...$ids,
            'sqlstate' => StorableValue::sqlState($e),
            'driver_code' => $e->errorInfo[1] ?? null,
        ]);
    }

    private function rollup(Conversation $conversation): void
    {
        $latest = DirectMessage::withoutGlobalScopes()
            ->where('conversation_id', $conversation->id)
            // Postgres puts nulls first when descending.
            ->orderByRaw('remote_created_at is null')
            ->orderByDesc('remote_created_at')
            ->first();

        $unread = DirectMessage::withoutGlobalScopes()
            ->where('conversation_id', $conversation->id)
            ->where('direction', MessageDirection::Inbound->value)
            ->when($conversation->read_at !== null, fn ($q) => $q->where('remote_created_at', '>', $conversation->read_at))
            ->count();

        $conversation->forceFill([
            'last_message_at' => $latest?->remote_created_at,
            'last_message_preview' => $latest ? Str::limit((string) $latest->text, 140) : null,
            'unread_count' => $unread,
        ])->save();
    }
}
