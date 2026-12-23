<?php

declare(strict_types=1);

namespace App\Http\Requests\Messaging;

use App\Models\Conversation;
use App\Support\ReplyMediaRules;
use Illuminate\Foundation\Http\FormRequest;

class RespondToMessageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        /** @var Conversation $conversation */
        $conversation = $this->route('conversation');

        // Zero on Bluesky, so `max:0` is what rejects an attachment there.
        return [
            'text' => ['required_without:media', 'nullable', 'string', 'max:1000'],
            ...ReplyMediaRules::rules($conversation->workspace_id, $conversation->platform, ReplyMediaRules::KIND_DM),
        ];
    }
}
