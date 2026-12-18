<?php

use App\Enums\ErrorKind;
use App\Enums\PostStatus;
use App\Enums\PostTargetStatus;
use App\Mcp\Servers\ShoutrrrServer;
use App\Mcp\Tools\GetPostTool;
use App\Models\ConnectedAccount;
use App\Models\Post;
use App\Models\PostTarget;
use App\Support\PostView;

test('post view exposes per-target publish status and root published_at', function () {
    $post = Post::factory()->create(['status' => PostStatus::Partial, 'published_at' => now()]);
    PostTarget::factory()->for($post)->create([
        'status' => PostTargetStatus::Failed->value,
        'error_kind' => ErrorKind::RateLimited->value,
        'error_message' => 'slow down',
        'attempts' => 3,
        'remote_id' => 'abc',
    ]);

    $view = PostView::make($post->fresh(['targets.account', 'media']));

    expect($view['published_at'])->not->toBeNull()
        ->and($view['targets'][0]['status'])->toBe('failed')
        ->and($view['targets'][0]['error_kind'])->toBe('rate_limited')
        ->and($view['targets'][0]['error_message'])->toBe('slow down')
        ->and($view['targets'][0]['attempts'])->toBe(3)
        ->and($view['targets'][0]['remote_id'])->toBe('abc');
});

test('each target carries its public link in REST and MCP', function () {
    [$user, $workspace, $token] = issuedKey();
    $post = Post::factory()->for($workspace)->create(['status' => PostStatus::Partial]);
    foreach (['123' => 'x', '1_2' => 'facebook'] as $remoteId => $platform) {
        $account = ConnectedAccount::factory()->for($workspace)->create(['platform' => $platform, 'handle' => '@jack']);
        PostTarget::factory()->for($post)->create(['connected_account_id' => $account->id, 'platform' => $platform, 'remote_id' => (string) $remoteId]);
    }
    $links = ['x' => 'https://x.com/jack/status/123', 'facebook' => null];

    $rest = $this->withToken($token)->getJson("/api/v1/posts/{$post->id}")->assertOk()->json('post.targets');
    bindTokenToWorkspace($user, $workspace);
    $mcp = structuredContentOf(ShoutrrrServer::actingAs($user)->tool(GetPostTool::class, ['post_id' => $post->id])->assertOk());
    $declared = app(GetPostTool::class)->toArray()['outputSchema']['properties']['targets']['items']['properties'];

    expect(array_column($rest, 'url', 'platform'))->toEqualCanonicalizing($links)
        ->and(array_column($mcp['targets'], 'url', 'platform'))->toEqualCanonicalizing($links)
        ->and($declared['url']['type'])->toBe(['string', 'null']);
});
