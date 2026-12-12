<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Exceptions\TokenRefreshException;
use App\Http\Requests\Messaging\RespondToMessageRequest;
use App\Mcp\Tools\Concerns\WorkspaceTool;
use App\Models\Conversation;
use App\Services\Engagement\EngagementActionFailed;
use App\Services\Messaging\MessagingInbox;
use App\Support\InstanceSettings;
use App\Support\MessageListItem;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;

#[Description('Act on a private message conversation from list-conversations-tool: reply (send a DM with text and/or media_ids from add-post-media-tool, where the platform allows attachments), mark_read or archive. reply sends a message to a real person and requires confirm=true after the human approves.')]
class ManageConversationTool extends WorkspaceTool
{
    public function shouldRegister(InstanceSettings $settings): bool
    {
        return $settings->messagesEnabled();
    }

    public function handle(Request $request, MessagingInbox $inbox): Response
    {
        if ($this->bindWorkspace($request) === null) {
            return Response::error('This connection is not bound to a workspace. Reconnect and select a workspace.');
        }

        $validated = $request->validate([
            'conversation_id' => ['required', 'string'],
            'action' => ['required', 'in:reply,mark_read,archive'],
            'text' => ['nullable', 'string'],
            'media_ids' => ['array'],
            'media_ids.*' => ['string'],
            'confirm' => ['boolean'],
        ]);

        $conversation = Conversation::query()->whereKey($validated['conversation_id'])->first();
        if ($conversation === null) {
            return Response::error('No conversation with that id exists in this workspace.');
        }

        if ($validated['action'] !== 'reply') {
            $validated['action'] === 'archive' ? $inbox->archive($conversation) : $inbox->markRead($conversation);

            return $this->json(['done' => $validated['action']]);
        }

        Validator::make(
            array_filter(['text' => $validated['text'] ?? null, 'media' => $validated['media_ids'] ?? null], fn (mixed $v): bool => $v !== null),
            RespondToMessageRequest::rulesFor($conversation),
        )->validate();

        if ($unconfirmed = $this->requireConfirmation($request, 'This will send a private message to '.($conversation->counterpart_handle ?? 'the other person').'.')) {
            return $unconfirmed;
        }

        try {
            $message = $inbox->respond($conversation, (string) ($validated['text'] ?? ''), array_values($validated['media_ids'] ?? []));
        } catch (EngagementActionFailed $e) {
            return Response::error($e->getMessage());
        } catch (TokenRefreshException) {
            return Response::error('Could not authenticate with the platform. Reconnect the account.');
        }

        return $this->json(['message' => MessageListItem::make($message)]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'conversation_id' => $schema->string()->description('Id of the conversation (from list-conversations-tool).')->required(),
            'action' => $schema->string()->enum(['reply', 'mark_read', 'archive'])->required(),
            'text' => $schema->string()->description('For action=reply: the message text, up to 1000 characters.'),
            'media_ids' => $schema->array()->items($schema->string())->description('For action=reply: media ids from add-post-media-tool that are not yet used elsewhere.'),
            'confirm' => $schema->boolean()->description('Must be true for reply.'),
        ];
    }
}
