<?php

declare(strict_types=1);

namespace App\Http\Requests\Engagement;

use App\Models\PostTargetReply;
use App\Support\ReplyMediaRules;
use Illuminate\Foundation\Http\FormRequest;

class RespondToReplyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        /** @var PostTargetReply $reply */
        $reply = $this->route('reply');
        $max = $reply->target?->account?->maxTextLength() ?? $reply->platform->maxLength();

        // Only fresh uploads in this workspace: media already owned by a post,
        // a message or another reply is refused, as are attachments on
        // platforms whose comments cannot carry them (see ReplyMediaRules).
        return [
            'text' => ['required_without:media', 'nullable', 'string', 'max:'.$max],
            ...ReplyMediaRules::rules($reply->workspace_id, $reply->platform),
        ];
    }
}
