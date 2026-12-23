<?php

declare(strict_types=1);

namespace App\Http\Controllers\Messaging;

use App\Http\Controllers\Controller;
use App\Http\Requests\Messaging\RespondToMessageRequest;
use App\Models\Conversation;
use App\Models\DirectMessage;
use App\Services\Messaging\MessageActions;
use App\Support\ConversationListItem;
use App\Support\MessageListItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class MessagingController extends Controller
{
    public function index(Request $request): InertiaResponse
    {
        $workspaceId = $request->user()->current_workspace_id;
        $showArchived = $request->boolean('archived');

        return Inertia::render('messages/index', [
            'conversations' => Inertia::scroll(fn () => Conversation::query()
                ->where('workspace_id', $workspaceId)
                ->when($showArchived, fn ($q) => $q->whereNotNull('archived_at'), fn ($q) => $q->whereNull('archived_at'))
                ->with('account')
                ->orderByDesc('last_message_at')
                ->paginate(30)
                ->through(fn (Conversation $c) => ConversationListItem::make($c)))->defer(),
            'filters' => ['archived' => $showArchived],
        ]);
    }

    public function thread(Conversation $conversation): JsonResponse
    {
        $messages = $conversation->messages()
            ->with('media')
            ->orderBy('remote_created_at')
            ->get()
            ->map(fn (DirectMessage $m) => MessageListItem::make($m));

        return response()->json(['conversation' => ConversationListItem::make($conversation), 'messages' => $messages]);
    }

    public function markRead(Conversation $conversation, MessageActions $actions): Response
    {
        $actions->markRead($conversation);

        return response()->noContent();
    }

    public function archive(Conversation $conversation, MessageActions $actions): Response
    {
        $actions->archive($conversation);

        return response()->noContent();
    }

    public function respond(RespondToMessageRequest $request, Conversation $conversation, MessageActions $actions): JsonResponse
    {
        /** @var list<string> $mediaIds */
        $mediaIds = $request->validated('media', []);

        $result = $actions->send($conversation, $request->string('text')->toString(), $mediaIds);

        if (! $result->isOk() || $result->row === null) {
            return response()->json(['status' => $result->status->value, 'message' => $result->message], $result->status->httpStatus());
        }

        return response()->json(['message' => MessageListItem::make($result->row)], 201);
    }
}
