<?php

declare(strict_types=1);

namespace App\Http\Controllers\Posts;

use App\Http\Controllers\Controller;
use App\Models\Post;
use App\Models\PostTarget;
use App\Services\Publishing\TargetRetrier;
use App\Support\PostView;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class PostTargetRetryController extends Controller
{
    public function store(Request $request, Post $post, PostTarget $target, TargetRetrier $retrier): JsonResponse|RedirectResponse
    {
        abort_unless($request->user()->can('update', $post), 403);
        abort_unless($target->status->isRetryable(), 409);

        $retrier->retry($post, $target);

        if ($request->headers->has('X-Inertia')) {
            return back();
        }

        return response()->json(['post' => PostView::make($post->fresh(['targets.account', 'media']))]);
    }
}
