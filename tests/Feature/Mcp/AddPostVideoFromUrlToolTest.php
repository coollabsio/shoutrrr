<?php

use App\Enums\McpAccess;
use App\Mcp\Servers\ShoutrrrServer;
use App\Mcp\Tools\AddPostVideoFromUrlTool;
use App\Models\Post;
use App\Models\PostMedia;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Posts\MediaStorageService;

/**
 * @return array{0: User, 1: Workspace}
 */
function videoUrlActor(McpAccess $access = McpAccess::Full): array
{
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $user->forceFill(['current_workspace_id' => $workspace->id])->save();
    bindTokenToWorkspace($user, $workspace, $access);

    return [$user, $workspace];
}

function fakeVideoFetch(Workspace $workspace): PostMedia
{
    $video = PostMedia::factory()->video()->for($workspace)->create(['post_id' => null, 'size_bytes' => 2048]);
    $service = Mockery::mock(MediaStorageService::class);
    $service->shouldReceive('storeVideoFromUrl')->once()->with($workspace->id, 'https://cdn.example.com/clip.mp4')->andReturn($video);
    app()->instance(MediaStorageService::class, $service);

    return $video;
}

test('add_post_video_from_url stores a video and attaches it after existing media', function (): void {
    [$user, $workspace] = videoUrlActor();
    $post = Post::factory()->for($workspace)->create();
    PostMedia::factory()->for($workspace)->create(['post_id' => $post->id, 'position' => 0]);
    $video = fakeVideoFetch($workspace);

    ShoutrrrServer::actingAs($user)->tool(AddPostVideoFromUrlTool::class, [
        'url' => 'https://cdn.example.com/clip.mp4',
        'post_id' => $post->id,
        'alt_text' => 'a clip',
    ])->assertOk()->assertStructuredContent(fn ($json) => $json
        ->where('id', $video->id)
        ->where('mime', 'video/mp4')
        ->where('duration_seconds', $video->duration_seconds)
        ->where('size_bytes', 2048)
        ->where('post_id', $post->id)
        ->etc());

    $video->refresh();
    expect($video->post_id)->toBe($post->id)
        ->and($video->position)->toBe(1)
        ->and($video->alt_text)->toBe('a clip');
});

test('add_post_video_from_url without a post leaves the video unattached', function (): void {
    [$user, $workspace] = videoUrlActor();
    $video = fakeVideoFetch($workspace);

    ShoutrrrServer::actingAs($user)->tool(AddPostVideoFromUrlTool::class, ['url' => 'https://cdn.example.com/clip.mp4'])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json->where('id', $video->id)->where('post_id', null)->etc());

    expect($video->fresh()->post_id)->toBeNull();
});

test('add_post_video_from_url surfaces fetch errors', function (): void {
    [$user] = videoUrlActor();
    $service = Mockery::mock(MediaStorageService::class);
    $service->shouldReceive('storeVideoFromUrl')->andThrow(new RuntimeException('The video has no readable duration.'));
    app()->instance(MediaStorageService::class, $service);

    ShoutrrrServer::actingAs($user)->tool(AddPostVideoFromUrlTool::class, ['url' => 'https://cdn.example.com/clip.mp4'])
        ->assertHasErrors()
        ->assertSee('The video has no readable duration.');
});

test('add_post_video_from_url refuses a post in another workspace', function (): void {
    [$user, $workspace] = videoUrlActor();
    $foreign = Post::factory()->create();
    $service = Mockery::mock(MediaStorageService::class);
    $service->shouldNotReceive('storeVideoFromUrl');
    app()->instance(MediaStorageService::class, $service);

    ShoutrrrServer::actingAs($user)->tool(AddPostVideoFromUrlTool::class, [
        'url' => 'https://cdn.example.com/clip.mp4',
        'post_id' => $foreign->id,
    ])->assertHasErrors();
});

test('add_post_video_from_url is hidden from read-only connections', function (): void {
    [$user] = videoUrlActor(McpAccess::ReadOnly);

    ShoutrrrServer::actingAs($user)->tools()->assertNotRegistered([AddPostVideoFromUrlTool::class]);
});
