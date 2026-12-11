<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\PostTargetReply;
use App\Services\Engagement\CommentActions;
use App\Services\Engagement\CommentInbox;
use App\Services\Engagement\CommentResponses;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Comment threads on your published posts, grouped exactly as the web inbox
 * groups them. Read and archive act on a whole thread.
 */
class CommentThreadsController extends Controller
{
    public function __construct(private readonly CommentInbox $inbox) {}

    /**
     * List comment threads.
     *
     * Newest activity first. `status` is `unread`, `read`, `archived` or `all`;
     * without it, every thread that is not archived. `id` is the thread's
     * opening comment; pass it (or any comment id in the thread) to the thread
     * and reply endpoints.
     */
    public function index(Request $request, CommentResponses $responses): JsonResponse
    {
        return response()->json($responses->threads($request->validate(CommentResponses::filterRules(paginated: true))));
    }

    /**
     * Show a comment thread.
     *
     * Every comment in the thread, oldest first, ours included. `{id}` may be
     * any comment id in the thread. Reading a thread does not mark it read.
     */
    public function show(string $id, CommentResponses $responses): JsonResponse
    {
        return response()->json($responses->thread($this->findCommentOrFail($id)));
    }

    /**
     * Mark a comment thread read.
     */
    public function read(string $id, CommentActions $actions): Response
    {
        $actions->markThreadRead($this->findCommentOrFail($id));

        return response()->noContent();
    }

    /**
     * Archive a comment thread.
     */
    public function archive(string $id, CommentActions $actions): Response
    {
        $actions->archiveThread($this->findCommentOrFail($id));

        return response()->noContent();
    }

    /**
     * Mark all comments read.
     *
     * Takes the same filters as the thread list. Returns how many comments
     * changed.
     */
    public function readAll(Request $request, CommentActions $actions): JsonResponse
    {
        $input = $request->validate(CommentResponses::filterRules());

        return response()->json(['marked' => $actions->markAllRead(CommentResponses::filters($input))]);
    }

    private function findCommentOrFail(string $id): PostTargetReply
    {
        return $this->inbox->find($id) ?? abort(404, 'No comment with that id exists in this workspace.');
    }
}
