<?php

use App\Enums\Platform;
use App\Mcp\Servers\ShoutrrrServer;
use App\Mcp\Tools\CreatePostTool;
use App\Mcp\Tools\UpdatePostTool;
use App\Models\ConnectedAccount;
use App\Models\Post;
use App\Models\PostMedia;
use App\Models\PostTarget;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Testing\Fluent\AssertableJson;

/**
 * @return array{0: User, 1: Workspace}
 */
function parityActor(): array
{
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $user->forceFill(['current_workspace_id' => $workspace->id])->save();
    bindTokenToWorkspace($user, $workspace);

    return [$user, $workspace];
}

test('create_post accepts targets, segments and media_ids', function (): void {
    [$user, $workspace] = parityActor();
    $x = ConnectedAccount::factory()->for($workspace)->create(['platform' => Platform::X->value]);
    $media = PostMedia::factory()->for($workspace)->create(['post_id' => null]);

    ShoutrrrServer::actingAs($user)->tool(CreatePostTool::class, [
        'base_text' => null,
        'segments' => ['first', 'second'],
        'destination' => ['kind' => 'all'],
        'media_ids' => [$media->id],
        'targets' => [['connected_account_id' => $x->id, 'content_override' => ['text' => 'x version']]],
    ])->assertOk()->assertStructuredContent(fn (AssertableJson $json) => $json
        ->where('segments', ['first', 'second'])
        ->where('media.0.id', $media->id)
        ->etc());

    expect(PostTarget::query()->where('connected_account_id', $x->id)->sole()->sections)->toBe(['x version']);
});

test('create_post rejects an unsupported format', function (): void {
    [$user, $workspace] = parityActor();
    $x = ConnectedAccount::factory()->for($workspace)->create(['platform' => Platform::X->value]);

    ShoutrrrServer::actingAs($user)->tool(CreatePostTool::class, [
        'base_text' => 'reel?',
        'destination' => ['kind' => 'all'],
        'targets' => [['connected_account_id' => $x->id, 'format' => 'reels']],
    ])->assertHasErrors();
});

test('update_post rejects an unsupported format', function (): void {
    [$user, $workspace] = parityActor();
    $x = ConnectedAccount::factory()->for($workspace)->create(['platform' => Platform::X->value]);
    $post = Post::factory()->for($workspace)->create();

    ShoutrrrServer::actingAs($user)->tool(UpdatePostTool::class, [
        'post_id' => $post->id,
        'base_text' => 'reel?',
        'destination' => ['kind' => 'all'],
        'targets' => [['connected_account_id' => $x->id, 'format' => 'reels']],
    ])->assertHasErrors();
});

test('create_post and update_post schemas declare the full post input', function (string $class): void {
    $properties = app($class)->toArray()['inputSchema']['properties'];

    expect($properties)->toHaveKeys(['base_text', 'segments', 'mentions', 'destination', 'targets', 'media_ids', 'auto_repost', 'idempotency_key'])
        ->and($properties['targets']['items']['properties'])->toHaveKeys(['connected_account_id', 'format', 'auto_split', 'tiktok', 'content_override']);
})->with([CreatePostTool::class, UpdatePostTool::class]);

test('create_post with an empty segments list keeps base_text', function (): void {
    [$user] = parityActor();

    ShoutrrrServer::actingAs($user)->tool(CreatePostTool::class, [
        'base_text' => 'hello world',
        'segments' => [],
        'destination' => ['kind' => 'all'],
    ])->assertOk()->assertStructuredContent(fn (AssertableJson $json) => $json
        ->where('base_text', 'hello world')
        ->where('segments', ['hello world'])
        ->etc());
});
