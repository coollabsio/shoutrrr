<?php

use App\Enums\PostStatus;
use App\Mcp\Servers\ShoutrrrServer;
use App\Mcp\Tools\AddPostMediaTool;
use App\Mcp\Tools\GetMediaUploadUrlTool;
use App\Mcp\Tools\RemovePostMediaTool;
use App\Mcp\Tools\UpdateMediaTool;
use App\Mcp\Tools\UpdatePostTool;
use App\Models\Post;
use App\Models\PostMedia;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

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

function mediaUser(): array
{
    Storage::fake(config('filesystems.default'));
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $user->forceFill(['current_workspace_id' => $workspace->id])->save();
    bindTokenToWorkspace($user, $workspace);

    return [$user, $workspace];
}

test('get_media_upload_url signs a key inside the workspace', function (): void {
    [$user, $workspace] = mediaUser();

    ShoutrrrServer::actingAs($user)->tool(GetMediaUploadUrlTool::class, ['kind' => 'image'])
        ->assertOk()->assertSee('tmp/media/'.$workspace->id.'/')->assertSee('.img')->assertSee('"method": "PUT"')->assertSee('"headers": {}');
});

test('add_post_media registers an uploaded image and an uploaded video', function (): void {
    [$user, $workspace] = mediaUser();
    $imageKey = 'tmp/media/'.$workspace->id.'/'.Str::uuid().'.img';
    $videoKey = 'tmp/media/'.$workspace->id.'/'.Str::uuid().'.mp4';
    Storage::disk()->put($imageKey, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='));
    Storage::disk()->put($videoKey, "\x00\x00\x00\x20".'ftypisom'.str_repeat("\x00", 64));

    ShoutrrrServer::actingAs($user)->tool(AddPostMediaTool::class, ['upload_key' => $imageKey, 'alt_text' => 'a dot'])->assertOk();
    ShoutrrrServer::actingAs($user)->tool(AddPostMediaTool::class, [
        'upload_key' => $videoKey, 'kind' => 'video', 'width' => 1080, 'height' => 1920, 'duration_seconds' => 7,
    ])->assertOk();

    expect(PostMedia::query()->where('workspace_id', $workspace->id)->orderBy('kind')->pluck('mime')->all())->toBe(['image/png', 'video/mp4'])
        ->and(Storage::disk()->exists($imageKey))->toBeFalse()
        ->and(Storage::disk()->exists($videoKey))->toBeFalse();
});

test('add_post_media rejects an upload key from another workspace, of the wrong kind, or not an image', function (): void {
    [$user, $workspace] = mediaUser();
    $foreignKey = 'tmp/media/'.Workspace::factory()->create()->id.'/'.Str::uuid().'.img';
    $imageKey = 'tmp/media/'.$workspace->id.'/'.Str::uuid().'.img';
    $textKey = 'tmp/media/'.$workspace->id.'/'.Str::uuid().'.img';
    Storage::disk()->put($foreignKey, 'x');
    Storage::disk()->put($imageKey, 'x');
    Storage::disk()->put($textKey, 'not an image');

    ShoutrrrServer::actingAs($user)->tool(AddPostMediaTool::class, ['upload_key' => $foreignKey])->assertHasErrors(['Invalid upload key.']);
    ShoutrrrServer::actingAs($user)->tool(AddPostMediaTool::class, [
        'upload_key' => $imageKey, 'kind' => 'video', 'width' => 1, 'height' => 1, 'duration_seconds' => 1,
    ])->assertHasErrors(['Invalid upload key.']);
    ShoutrrrServer::actingAs($user)->tool(AddPostMediaTool::class, ['upload_key' => $textKey])->assertHasErrors();

    expect(PostMedia::query()->withoutGlobalScopes()->count())->toBe(0)
        ->and(Storage::disk()->exists($foreignKey))->toBeTrue();
});

test('update_media sets alt text on media of an editable post only', function (): void {
    [$user, $workspace] = mediaUser();
    $draft = Post::factory()->for($workspace)->create(['status' => PostStatus::Draft->value]);
    $published = Post::factory()->for($workspace)->create(['status' => PostStatus::Published->value]);
    $media = PostMedia::factory()->for($workspace)->create(['post_id' => $draft->id]);
    $locked = PostMedia::factory()->for($workspace)->create(['post_id' => $published->id, 'alt_text' => 'kept']);
    $foreign = PostMedia::factory()->for(Workspace::factory())->create(['alt_text' => 'theirs']);

    ShoutrrrServer::actingAs($user)->tool(UpdateMediaTool::class, ['media_id' => $media->id, 'alt_text' => 'A red bike'])->assertOk()->assertSee('A red bike');
    ShoutrrrServer::actingAs($user)->tool(UpdateMediaTool::class, ['media_id' => $locked->id, 'alt_text' => 'x'])->assertHasErrors();
    ShoutrrrServer::actingAs($user)->tool(UpdateMediaTool::class, ['media_id' => $foreign->id, 'alt_text' => 'x'])->assertHasErrors();

    expect($media->fresh()->alt_text)->toBe('A red bike')
        ->and($locked->fresh()->alt_text)->toBe('kept')
        ->and($foreign->newQueryWithoutScopes()->find($foreign->id)->alt_text)->toBe('theirs');
});

test('media on a post needs confirm to delete, and published media is locked', function (): void {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $user->forceFill(['current_workspace_id' => $workspace->id])->save();
    bindTokenToWorkspace($user, $workspace);
    $post = Post::factory()->for($workspace)->create(['status' => PostStatus::Scheduled]);
    $media = PostMedia::factory()->for($workspace)->create(['post_id' => $post->id]);
    $remove = fn (array $extra = []) => ShoutrrrServer::actingAs($user)->tool(RemovePostMediaTool::class, ['media_id' => $media->id, ...$extra]);

    $remove()->assertHasErrors();
    $post->forceFill(['status' => PostStatus::Published])->save();
    $remove(['confirm' => true])->assertHasErrors();
    expect(PostMedia::find($media->id))->not->toBeNull();

    $post->forceFill(['status' => PostStatus::Scheduled])->save();
    $remove(['confirm' => true])->assertOk();
    expect(PostMedia::find($media->id))->toBeNull();
});

test('a post cannot take media from another post', function (): void {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $user->forceFill(['current_workspace_id' => $workspace->id])->save();
    bindTokenToWorkspace($user, $workspace);
    $other = Post::factory()->for($workspace)->create();
    $media = PostMedia::factory()->for($workspace)->create(['post_id' => $other->id]);
    $post = Post::factory()->for($workspace)->create(['status' => PostStatus::Draft]);

    ShoutrrrServer::actingAs($user)->tool(UpdatePostTool::class, [
        'post_id' => $post->id, 'base_text' => 'x', 'destination' => ['kind' => 'all'], 'media_ids' => [$media->id],
    ]);

    expect($media->refresh()->post_id)->toBe($other->id);
});
