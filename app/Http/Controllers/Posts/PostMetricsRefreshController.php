<?php

declare(strict_types=1);

namespace App\Http\Controllers\Posts;

use App\Http\Controllers\Controller;
use App\Models\Post;
use App\Services\Metrics\PostAnalytics;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PostMetricsRefreshController extends Controller
{
    public function store(Request $request, Post $post, PostAnalytics $analytics): JsonResponse
    {
        $request->user()->can('view', $post) ?: abort(403);

        return response()->json($analytics->refresh($post));
    }
}
