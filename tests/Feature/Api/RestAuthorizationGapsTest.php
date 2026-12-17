<?php

use App\Models\Post;
use App\Models\PostMedia;
use App\Models\PostShare;

/**
 * Strip the api key holder's role of workspace.read so policy checks deny.
 */
function stripApiKeyRole(): void
{
    config(['kit.workspaces.roles.admin.permissions' => []]);
}

test('rest share links require post update rights', function (): void {
    [, $workspace, $token] = issuedKey();
    $post = Post::factory()->for($workspace)->create();
    $share = PostShare::factory()->for($post)->create();
    stripApiKeyRole();

    $this->withToken($token)->postJson("/api/v1/posts/{$post->id}/shares")->assertForbidden();
    $this->withToken($token)->deleteJson("/api/v1/posts/{$post->id}/shares/{$share->id}")->assertForbidden();

    expect($share->fresh()->revoked_at)->toBeNull();
});

test('rest media delete requires the upload gate', function (): void {
    [, $workspace, $token] = issuedKey();
    $media = PostMedia::factory()->for($workspace)->create(['post_id' => null]);
    stripApiKeyRole();

    $this->withToken($token)->deleteJson("/api/v1/media/{$media->id}")->assertForbidden();

    expect(PostMedia::query()->whereKey($media->id)->exists())->toBeTrue();
});
