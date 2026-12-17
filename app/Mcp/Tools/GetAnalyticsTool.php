<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\WorkspaceTool;
use App\Models\Post;
use App\Services\Metrics\PostAnalytics;
use App\Support\InstanceSettings;
use App\Support\MetricsPresenter;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;

#[Description('Post performance. Without post_id: the analytics page for the last `days` (followers per account, published posts, top and bottom posts by engagement, totals with change against the previous window). With post_id: that post\'s likes, comments, reposts, shares, saves and impressions per account; refresh=true fetches fresh numbers from the platforms first (at most 10 refreshes a minute).')]
class GetAnalyticsTool extends WorkspaceTool
{
    public function shouldRegister(InstanceSettings $settings): bool
    {
        return $settings->metricsEnabled();
    }

    public function handle(Request $request, PostAnalytics $analytics): Response
    {
        if ($this->bindWorkspace($request) === null) {
            return Response::error('This connection is not bound to a workspace. Reconnect and select a workspace.');
        }

        $validated = $request->validate([
            'days' => ['nullable', 'integer', 'between:7,365'],
            'post_id' => ['nullable', 'string'],
            'refresh' => ['boolean'],
        ]);

        if (($validated['post_id'] ?? null) === null) {
            if ($denied = $this->authorize($request, 'viewAny', Post::class)) {
                return $denied;
            }

            return $this->json($analytics->report($validated['days'] ?? 90));
        }

        $post = Post::query()->whereKey($validated['post_id'])->first();
        if ($post === null) {
            return Response::error('No post with that id exists in this workspace.');
        }

        if ($denied = $this->authorize($request, 'view', $post)) {
            return $denied;
        }

        if (! ($validated['refresh'] ?? false)) {
            return $this->json(MetricsPresenter::forPost($post));
        }

        $metrics = RateLimiter::attempt('mcp-metrics-refresh:'.$request->user()?->getAuthIdentifier(), 10, fn (): array => $analytics->refresh($post));

        return $metrics === false
            ? Response::error('Too many metric refreshes. Try again in a minute.')
            : $this->json($metrics);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'days' => $schema->integer()->min(7)->max(365)->description('Window for the workspace report. Default 90.'),
            'post_id' => $schema->string()->description('A post id for that post\'s own numbers instead of the workspace report.'),
            'refresh' => $schema->boolean()->description('With post_id: fetch fresh numbers from the platforms first.'),
        ];
    }
}
