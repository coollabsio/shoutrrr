<?php

declare(strict_types=1);

namespace App\Http\Controllers\Posts;

use App\Http\Controllers\Controller;
use App\Http\Requests\Post\StorePostMediaRequest;
use App\Models\Post;
use App\Models\PostMedia;
use App\Services\Posts\MediaStorageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PostMediaController extends Controller
{
    public function __construct(private readonly MediaStorageService $media) {}

    public function store(StorePostMediaRequest $request, Post $post): JsonResponse
    {
        abort_unless($post->status->isEditable(), 422, 'This post can no longer be edited.');

        $media = $this->media->store(
            $post->workspace_id,
            $request->file('file'),
            $request->validated('alt_text'),
        );

        return response()->json(['media' => $media->toView()], 201);
    }

    public function updateAlt(Post $post, PostMedia $media, Request $request): JsonResponse
    {
        abort_unless($media->workspace_id === $post->workspace_id, 404);
        abort_unless($post->status->isEditable(), 422, 'This post can no longer be edited.');

        $validated = $request->validate([
            'alt_text' => ['nullable', 'string', 'max:1000'],
        ]);

        $media->update(['alt_text' => $validated['alt_text']]);

        return response()->json(['media' => $media->refresh()->toView()]);
    }

    /**
     * Remove media from the post, or an upload not yet saved with it. Returns
     * 409 when the post is publishing or was sent, or the media went out with
     * a reply or message.
     */
    public function destroy(Post $post, PostMedia $media): JsonResponse
    {
        abort_unless($media->workspace_id === $post->workspace_id, 404);
        abort_unless($media->post_id === null || $media->post_id === $post->id, 404);

        if (($refusal = $media->removeUnlessRefused($media->post_id)) !== null) {
            return response()->json(['message' => $refusal], 409);
        }

        return response()->json(['deleted' => true]);
    }
}
