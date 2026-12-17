<?php

declare(strict_types=1);

namespace App\Http\Controllers\Messaging;

use App\Http\Controllers\Controller;
use App\Http\Requests\Messaging\RespondToMessageRequest;
use App\Models\Conversation;
use App\Services\Engagement\EngagementActionFailed;
use App\Services\Messaging\MessagingInbox;
use App\Support\ConversationListItem;
use App\Support\MessageListItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class MessagingController extends Controller
{
    public function index(Request $request, MessagingInbox $inbox): InertiaResponse
    {
        $workspaceId = $request->user()->current_workspace_id;
        $showArchived = $request->boolean('archived');

        return Inertia::render('messages/index', [
            'conversations' => Inertia::scroll(fn () => $inbox->conversations($workspaceId, $showArchived)
                ->paginate(30)
                ->through(fn (Conversation $c) => ConversationListItem::make($c)))->defer(),
            'filters' => ['archived' => $showArchived],
        ]);
    }

    public function thread(Conversation $conversation, MessagingInbox $inbox): JsonResponse
    {
        return response()->json($inbox->thread($conversation));
    }

    public function markRead(Conversation $conversation, MessagingInbox $inbox): Response
    {
        $inbox->markRead($conversation);

        return response()->noContent();
    }

    public function archive(Conversation $conversation, MessagingInbox $inbox): Response
    {
        $inbox->archive($conversation);

        return response()->noContent();
    }

    public function respond(RespondToMessageRequest $request, Conversation $conversation, MessagingInbox $inbox): JsonResponse
    {
        try {
            $row = $inbox->respond($conversation, $request->string('text')->toString(), $request->validated('media', []));
        } catch (EngagementActionFailed $e) {
            return response()->json(['status' => $e->status->value, 'message' => $e->detail], $e->status->httpStatus());
        }

        return response()->json(['message' => MessageListItem::make($row)], 201);
    }
}
