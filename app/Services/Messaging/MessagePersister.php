<?php

declare(strict_types=1);

namespace App\Services\Messaging;

use App\Dto\Messaging\FetchedConversation;
use App\Enums\MessageDirection;
use App\Events\DirectMessageReceived;
use App\Models\ConnectedAccount;
use App\Models\Conversation;
use App\Models\DirectMessage;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;

class MessagePersister
{
    /**
     * @param  list<FetchedConversation>  $conversations
     * @return int number of newly inserted inbound messages
     */
    public function persist(ConnectedAccount $account, array $conversations): int
    {
        $insertedInbound = 0;

        foreach ($conversations as $fetched) {
            $existing = Conversation::withoutGlobalScopes()
                ->where('connected_account_id', $account->id)
                ->where('remote_conversation_id', $fetched->remoteConversationId)
                ->first();

            // A conversation whose poll only surfaced outbound events (e.g. an X
            // re-poll right after we sent a reply) resolves the counterpart to
            // null. Don't let that wipe out the counterpart identity we already
            // stored from an earlier inbound message — only overwrite when the
            // freshly fetched value is non-null.
            $conversation = Conversation::withoutGlobalScopes()->updateOrCreate(
                [
                    'connected_account_id' => $account->id,
                    'remote_conversation_id' => $fetched->remoteConversationId,
                ],
                [
                    'workspace_id' => $account->workspace_id,
                    'platform' => $account->platform,
                    'counterpart_handle' => $fetched->counterpartHandle ?? $existing?->counterpart_handle,
                    'counterpart_name' => $fetched->counterpartName ?? $existing?->counterpart_name,
                    'counterpart_avatar_url' => $fetched->counterpartAvatarUrl ?? $existing?->counterpart_avatar_url,
                    'counterpart_remote_id' => $fetched->counterpartRemoteId ?? $existing?->counterpart_remote_id,
                    'messaging_window_expires_at' => $fetched->messagingWindowExpiresAt,
                    'last_synced_at' => Date::now(),
                ]
            );

            // Only a finished import writes the preview, so a conversation without one is
            // still on its first, even if another worker, or a run that died, created it.
            $isNew = $conversation->last_message_preview === null;
            $received = [];

            try {
                foreach ($fetched->messages as $message) {
                    $row = DirectMessage::withoutGlobalScopes()->updateOrCreate(
                        [
                            'conversation_id' => $conversation->id,
                            'remote_message_id' => $message->remoteMessageId,
                        ],
                        [
                            'workspace_id' => $account->workspace_id,
                            'direction' => $message->direction,
                            'author_remote_id' => $message->authorRemoteId,
                            'text' => $message->text,
                            'remote_created_at' => $message->remoteCreatedAt,
                            'is_ours' => $message->direction === MessageDirection::Outbound,
                            // Only overwrite attachments when the fetch actually parsed
                            // some. No connector does yet, so writing the empty list
                            // unconditionally would wipe the attachments we recorded for
                            // a message we sent ourselves — the next sync returns that
                            // same remote id and matches this updateOrCreate.
                            ...($message->attachments === [] ? [] : ['attachments' => $message->attachments]),
                        ]
                    );

                    if ($row->wasRecentlyCreated && $message->direction === MessageDirection::Inbound) {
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

        return $insertedInbound;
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
