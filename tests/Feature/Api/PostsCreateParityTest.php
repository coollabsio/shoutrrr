<?php

use App\Enums\Platform;
use App\Models\ConnectedAccount;
use App\Models\Post;
use App\Models\PostMedia;
use App\Models\PostTarget;

test('rest create attaches media_ids', function (): void {
    [, $workspace, $token] = issuedKey();
    ConnectedAccount::factory()->for($workspace)->create(['platform' => Platform::X->value]);
    $media = PostMedia::factory()->for($workspace)->create(['post_id' => null]);

    $id = $this->withToken($token)->postJson('/api/v1/posts', [
        'base_text' => 'with a picture',
        'destination' => ['kind' => 'all'],
        'media_ids' => [$media->id],
    ])->assertCreated()
        ->assertJsonCount(1, 'post.media')
        ->assertJsonPath('post.media.0.id', $media->id)
        ->json('post.id');

    expect($media->fresh()->post_id)->toBe($id);
});

test('rest create applies a per-account content override', function (): void {
    [, $workspace, $token] = issuedKey();
    $x = ConnectedAccount::factory()->for($workspace)->create(['platform' => Platform::X->value]);
    ConnectedAccount::factory()->for($workspace)->create(['platform' => Platform::Bluesky->value]);

    $id = $this->withToken($token)->postJson('/api/v1/posts', [
        'base_text' => 'everyone',
        'destination' => ['kind' => 'all'],
        'targets' => [['connected_account_id' => $x->id, 'content_override' => ['text' => 'x only']]],
    ])->assertCreated()->json('post.id');

    $target = PostTarget::query()->where('post_id', $id)->where('connected_account_id', $x->id)->sole();
    expect($target->sections)->toBe(['x only']);
});

test('rest create without media or overrides still creates a plain draft', function (): void {
    [, , $token] = issuedKey();

    $this->withToken($token)->postJson('/api/v1/posts', ['base_text' => 'plain', 'destination' => ['kind' => 'all']])
        ->assertCreated()
        ->assertJsonPath('post.base_text', 'plain');

    expect(Post::query()->count())->toBe(1);
});

test('rest create rejects media from another workspace', function (): void {
    [, , $token] = issuedKey();
    $foreign = PostMedia::factory()->create(['post_id' => null]);

    $this->withToken($token)->postJson('/api/v1/posts', [
        'base_text' => 'x',
        'destination' => ['kind' => 'all'],
        'media_ids' => [$foreign->id],
    ]);

    expect($foreign->fresh()->post_id)->toBeNull();
});

test('rest create with an empty segments list keeps base_text', function (): void {
    [, , $token] = issuedKey();

    $this->withToken($token)->postJson('/api/v1/posts', [
        'base_text' => 'hello world',
        'segments' => [],
        'destination' => ['kind' => 'all'],
    ])->assertCreated()
        ->assertJsonPath('post.base_text', 'hello world')
        ->assertJsonPath('post.segments', ['hello world']);
});
