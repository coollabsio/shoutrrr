<?php

use App\Mcp\Servers\ShoutrrrServer;
use App\Mcp\Tools\AddPostMediaTool;
use App\Mcp\Tools\RemovePostMediaTool;
use App\Models\PostMedia;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;

test('add_post_media downloads a public image into the workspace', function (): void {
    Storage::fake('public');
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
    // example.com resolves to public IPs; Http::fake intercepts the HTTP call.
    Http::fake(['https://example.com/*' => Http::response($png, 200, ['Content-Type' => 'image/png'])]);

    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $user->forceFill(['current_workspace_id' => $workspace->id])->save();
    bindTokenToWorkspace($user, $workspace);

    $response = ShoutrrrServer::actingAs($user)->tool(AddPostMediaTool::class, [
        'url' => 'https://example.com/a.png', 'alt_text' => 'a dot',
    ]);

    $response->assertOk();
    expect(PostMedia::query()->where('workspace_id', $workspace->id)->count())->toBe(1);
});

test('add_post_media downloads a public mp4 as a video', function (): void {
    Storage::fake('public');
    Http::fake(['https://example.com/*' => Http::response("\x00\x00\x00\x20".'ftypisom'.str_repeat("\x00", 64))]);
    Process::fake(['*' => Process::result(json_encode([
        'format' => ['duration' => '12.3'], 'streams' => [['width' => 1080, 'height' => 1920]],
    ]))]);

    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $user->forceFill(['current_workspace_id' => $workspace->id])->save();
    bindTokenToWorkspace($user, $workspace);

    ShoutrrrServer::actingAs($user)->tool(AddPostMediaTool::class, [
        'url' => 'https://example.com/a.mp4', 'kind' => 'video', 'alt_text' => 'a clip',
    ])->assertOk();

    $media = PostMedia::query()->where('workspace_id', $workspace->id)->sole();
    expect([$media->kind, $media->mime, $media->duration_seconds, $media->alt_text])
        ->toBe(['video', 'video/mp4', 13, 'a clip']);
});

test('remove_post_media deletes a media row in the workspace', function (): void {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $user->forceFill(['current_workspace_id' => $workspace->id])->save();
    bindTokenToWorkspace($user, $workspace);

    $media = PostMedia::factory()->for($workspace)->create();

    $response = ShoutrrrServer::actingAs($user)->tool(RemovePostMediaTool::class, ['media_id' => $media->id]);

    $response->assertOk();
    expect(PostMedia::find($media->id))->toBeNull();
});
