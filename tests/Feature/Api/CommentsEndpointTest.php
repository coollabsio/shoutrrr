<?php

use App\Dto\Engagement\ReplyActionResult;
use App\Dto\Engagement\ReplyPostResult;
use App\Enums\Platform;
use App\Enums\ReplyStatus;
use App\Enums\SendStatus;
use App\Jobs\SendReply;
use App\Models\ConnectedAccount;
use App\Models\ConnectedAccountSecret;
use App\Models\IdempotencyKey;
use App\Models\Post;
use App\Models\PostMedia;
use App\Models\PostTarget;
use App\Models\PostTargetReply;
use App\Models\Workspace;
use App\Services\Engagement\Contracts\EngagementConnector;
use App\Services\Engagement\EngagementConnectorRegistry;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Exceptions;
use Mockery\MockInterface;

/**
 * An X account with a post target and one incoming base comment on it.
 *
 * @return array{account: ConnectedAccount, target: PostTarget, post: Post, comment: PostTargetReply}
 */
function commentsApiSeed(Workspace $workspace, string $remoteReplyId = '900'): array
{
    $account = ConnectedAccount::factory()->create([
        'workspace_id' => $workspace->id,
        'platform' => Platform::X,
        'token_expires_at' => now()->addHour(),
    ]);
    ConnectedAccountSecret::factory()->create(['connected_account_id' => $account->id, 'access_token' => 'tok']);

    $post = Post::factory()->create(['workspace_id' => $workspace->id]);
    $target = PostTarget::factory()->for($post)->for($account, 'account')
        ->create(['platform' => Platform::X, 'remote_id' => 'post-'.$remoteReplyId]);

    $comment = PostTargetReply::factory()->for($target, 'target')->create([
        'workspace_id' => $workspace->id,
        'platform' => Platform::X,
        'remote_reply_id' => $remoteReplyId,
        'parent_remote_id' => 'post-'.$remoteReplyId,
        'conversation_remote_id' => $remoteReplyId,
        'remote_created_at' => now()->subHours(2),
        'status' => ReplyStatus::Pending,
    ]);

    return ['account' => $account, 'target' => $target, 'post' => $post, 'comment' => $comment];
}

/**
 * A child comment under `$parent` in the same conversation.
 */
function commentsApiChild(PostTargetReply $parent, string $remoteReplyId, array $overrides = []): PostTargetReply
{
    return PostTargetReply::factory()->for($parent->target, 'target')->create([
        'workspace_id' => $parent->workspace_id,
        'platform' => $parent->platform,
        'remote_reply_id' => $remoteReplyId,
        'parent_remote_id' => $parent->remote_reply_id,
        'conversation_remote_id' => $parent->conversationRemoteIdForChild(),
        'remote_created_at' => now()->subHour(),
        'status' => ReplyStatus::Pending,
        ...$overrides,
    ]);
}

/**
 * Bind a mocked engagement connector and return it for expectations.
 */
function commentsApiConnector(): MockInterface
{
    $connector = Mockery::mock(EngagementConnector::class);
    $registry = Mockery::mock(EngagementConnectorRegistry::class);
    $registry->shouldReceive('for')->andReturn($connector);
    app()->instance(EngagementConnectorRegistry::class, $registry);

    return $connector;
}

test('lists threads with the inbox grouping and filters', function (): void {
    [, $workspace, $token] = issuedKey('read');
    commentsApiConnector();
    $first = commentsApiSeed($workspace, '900');
    $child = commentsApiChild($first['comment'], '901', ['read_at' => now()]);
    $second = commentsApiSeed($workspace, '800');
    $second['comment']->forceFill(['read_at' => now()])->save();
    commentsApiChild($child, '902', ['is_ours' => true, 'read_at' => now(), 'remote_created_at' => now()->subMinutes(5)]);
    commentsApiChild($second['comment'], '802', ['is_ours' => true, 'read_at' => now(), 'send_status' => SendStatus::Failed]);

    $all = $this->withToken($token)->getJson('/api/v1/comment-threads')->assertOk();

    expect($all->json('data'))->toHaveCount(2)
        ->and($all->json('has_more'))->toBeFalse()
        ->and($all->json('next_cursor'))->toBeNull()
        ->and($all->json('data.0.id'))->toBe($first['comment']->id)
        ->and($all->json('data.0.latest_comment.id'))->toBe($child->id)
        ->and($all->json('data.0.comment_count'))->toBe(2)
        ->and($all->json('data.0.unread_count'))->toBe(1)
        ->and($all->json('data.0.read'))->toBeFalse()
        ->and($all->json('data.0.archived'))->toBeFalse()
        ->and($all->json('data.0.responded'))->toBeTrue()
        ->and($all->json('data.1.responded'))->toBeFalse()
        ->and($all->json('data.0.platform'))->toBe('x')
        ->and($all->json('data.0.post_id'))->toBe($first['post']->id)
        ->and($all->json('data.0.post_target_id'))->toBe($first['target']->id)
        ->and($all->json('data.0.connected_account_id'))->toBe($first['account']->id)
        ->and($all->json('data.0.latest_comment.author'))->toHaveKeys(['handle', 'name', 'avatar_url'])
        ->and($all->json('data.0.capabilities'))->toBe(['reply' => true, 'reply_media' => true, 'like' => true])
        ->and($all->json('data.1.id'))->toBe($second['comment']->id)
        ->and($all->json('data.1.read'))->toBeTrue();

    $this->withToken($token)->getJson('/api/v1/comment-threads?status=unread')
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $first['comment']->id);
    $this->withToken($token)->getJson("/api/v1/comment-threads?account_id={$second['account']->id}")
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $second['comment']->id);
    $this->withToken($token)->getJson("/api/v1/comment-threads?post_id={$first['post']->id}")
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $first['comment']->id);
});

test('thread list paginates with an opaque cursor and rejects a bad one', function (): void {
    [, $workspace, $token] = issuedKey('read');
    commentsApiSeed($workspace, '900');
    commentsApiSeed($workspace, '800');
    commentsApiSeed($workspace, '700');

    $first = $this->withToken($token)->getJson('/api/v1/comment-threads?limit=2')->assertOk();

    expect($first->json('data'))->toHaveCount(2)
        ->and($first->json('has_more'))->toBeTrue()
        ->and($first->json('next_cursor'))->toBeString();

    $second = $this->withToken($token)->getJson('/api/v1/comment-threads?limit=2&cursor='.$first->json('next_cursor'))->assertOk();

    expect($second->json('data'))->toHaveCount(1)
        ->and($second->json('has_more'))->toBeFalse()
        ->and($second->json('next_cursor'))->toBeNull();

    $this->withToken($token)->getJson('/api/v1/comment-threads?cursor=not-a-cursor')->assertUnprocessable()->assertJsonValidationErrors('cursor');
    $this->withToken($token)->getJson('/api/v1/comment-threads?status=bogus')->assertUnprocessable()->assertJsonValidationErrors('status');
    $this->withToken($token)->getJson('/api/v1/comment-threads?limit=101')->assertUnprocessable()->assertJsonValidationErrors('limit');
});

test('an agent that reads each page of unread threads reaches every thread', function (): void {
    [, $workspace, $token] = issuedKey('read');
    // Same timestamp on all five, so only the tie-breakers order them.
    $expected = collect(['900', '800', '700', '600', '500'])
        ->map(fn (string $remoteId): string => commentsApiSeed($workspace, $remoteId)['comment']->id)
        ->all();

    $seen = [];
    $cursor = null;
    do {
        $page = $this->withToken($token)
            ->getJson('/api/v1/comment-threads?status=unread&limit=2'.($cursor === null ? '' : '&cursor='.urlencode($cursor)))
            ->assertOk();
        foreach ($page->json('data') as $thread) {
            $seen[] = $thread['id'];
            PostTargetReply::query()->whereKey($thread['id'])->update(['read_at' => now()]);
        }
        $cursor = $page->json('next_cursor');
    } while ($cursor !== null);

    expect($seen)->toHaveCount(5)->toEqualCanonicalizing($expected);
});

test('thread list never includes another workspace comments', function (): void {
    [, $workspace, $token] = issuedKey('read');
    $mine = commentsApiSeed($workspace, '900');
    commentsApiSeed(Workspace::factory()->create(), '800');

    $this->withToken($token)->getJson('/api/v1/comment-threads?status=all')
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $mine['comment']->id);
});

test('thread show is pure and accepts any comment id in the thread', function (): void {
    [, $workspace, $token] = issuedKey('read');
    $seed = commentsApiSeed($workspace, '900');
    $child = commentsApiChild($seed['comment'], '901');
    $ours = commentsApiChild($child, '902', ['is_ours' => true, 'read_at' => now(), 'send_status' => SendStatus::Sent]);
    $media = PostMedia::factory()->create(['workspace_id' => $workspace->id, 'post_target_reply_id' => $ours->id, 'alt_text' => 'a cat']);
    commentsApiSeed($workspace, '800');

    foreach ([$seed['comment']->id, $child->id, $ours->id] as $id) {
        $response = $this->withToken($token)->getJson("/api/v1/comment-threads/{$id}")->assertOk();

        expect(array_column($response->json('comments'), 'id'))->toBe([$seed['comment']->id, $child->id, $ours->id])
            ->and($response->json('post_excerpt'))->toBe($seed['post']->excerpt());
    }

    expect($response->json('comments.2.is_ours'))->toBeTrue()
        ->and($response->json('comments.2.send_status'))->toBe('sent')
        ->and($response->json('comments.2.media'))->toBe([[
            'id' => $media->id, 'url' => $media->url(), 'mime' => $media->mime, 'alt_text' => 'a cat',
        ]])
        ->and($response->json('comments.0.read'))->toBeFalse()
        ->and($response->json('comments.0.author'))->toHaveKeys(['handle', 'name', 'avatar_url'])
        ->and($seed['comment']->fresh()->read_at)->toBeNull()
        ->and($child->fresh()->read_at)->toBeNull();
});

test('cross-workspace comment id is 404 and never sends', function (): void {
    [, , $token] = issuedKey('write');
    $foreign = commentsApiSeed(Workspace::factory()->create(), '900');
    commentsApiConnector()->shouldReceive('postReply')->never();

    $id = $foreign['comment']->id;

    $this->withToken($token)->getJson("/api/v1/comment-threads/{$id}")->assertNotFound();
    $this->withToken($token)->postJson("/api/v1/comments/{$id}/replies", ['text' => 'hi'])->assertNotFound();
    $this->withToken($token)->postJson("/api/v1/comments/{$id}/like")->assertNotFound();
    $this->withToken($token)->deleteJson("/api/v1/comments/{$id}")->assertNotFound();
    $this->withToken($token)->postJson("/api/v1/comment-threads/{$id}/read")->assertNotFound();
    $this->withToken($token)->postJson("/api/v1/comment-threads/{$id}/archive")->assertNotFound();
    $this->withToken($token)->getJson('/api/v1/comment-threads/not-a-uuid')->assertNotFound();

    expect($foreign['comment']->fresh()->read_at)->toBeNull()
        ->and($foreign['comment']->fresh()->status)->toBe(ReplyStatus::Pending);
});

test('a text reply posts synchronously and returns 201 with the comment', function (): void {
    [, $workspace, $token] = issuedKey('write');
    $seed = commentsApiSeed($workspace);
    commentsApiConnector()->shouldReceive('postReply')->once()->andReturn(ReplyPostResult::ok('x-mine'));

    $response = $this->withToken($token)->postJson("/api/v1/comments/{$seed['comment']->id}/replies", ['text' => 'thanks!'])
        ->assertCreated();

    expect($response->json('comment.text'))->toBe('thanks!')
        ->and($response->json('comment.is_ours'))->toBeTrue()
        ->and($response->json('comment.media'))->toBe([])
        ->and($seed['comment']->fresh()->status)->toBe(ReplyStatus::Responded);
});

test('reply with media_ids sends via background and returns 202', function (): void {
    Bus::fake();
    [, $workspace, $token] = issuedKey('write');
    $seed = commentsApiSeed($workspace);
    $media = PostMedia::factory()->create(['workspace_id' => $workspace->id]);
    commentsApiConnector()->shouldReceive('postReply')->never();

    $response = $this->withToken($token)->postJson("/api/v1/comments/{$seed['comment']->id}/replies", [
        'text' => 'look', 'media_ids' => [$media->id],
    ])->assertStatus(202);

    expect($response->json('send_status'))->toBe('sending')
        ->and($response->json('comment.send_status'))->toBe('sending')
        ->and($response->json('comment.is_ours'))->toBeTrue();

    Bus::assertDispatched(SendReply::class, fn (SendReply $job): bool => $job->mediaIds === [$media->id]);
});

test('reply rejects media from another workspace or already attached with 422', function (): void {
    Bus::fake();
    [, $workspace, $token] = issuedKey('write');
    $seed = commentsApiSeed($workspace);
    $foreign = PostMedia::factory()->create();
    $attached = PostMedia::factory()->create(['workspace_id' => $workspace->id, 'post_id' => $seed['post']->id]);
    commentsApiConnector()->shouldReceive('postReply')->never();

    $this->withToken($token)->postJson("/api/v1/comments/{$seed['comment']->id}/replies", [
        'text' => 'look', 'media_ids' => [$foreign->id],
    ])->assertUnprocessable()->assertJsonValidationErrors('media_ids.0');

    $this->withToken($token)->withHeader('Idempotency-Key', 'k-media')->postJson("/api/v1/comments/{$seed['comment']->id}/replies", [
        'text' => 'look', 'media_ids' => [$attached->id],
    ])->assertUnprocessable()->assertJsonValidationErrors('media_ids.0');

    expect(IdempotencyKey::query()->count())->toBe(0);
    Bus::assertNotDispatched(SendReply::class);
});

test('a replayed background send does not dispatch again', function (): void {
    Bus::fake();
    [, $workspace, $token] = issuedKey('write');
    $seed = commentsApiSeed($workspace);
    $media = PostMedia::factory()->create(['workspace_id' => $workspace->id]);
    commentsApiConnector()->shouldReceive('postReply')->never();
    $body = ['text' => 'look', 'media_ids' => [$media->id]];
    $url = "/api/v1/comments/{$seed['comment']->id}/replies";

    $first = $this->withToken($token)->withHeader('Idempotency-Key', 'bg-1')->postJson($url, $body)
        ->assertStatus(202)->assertHeaderMissing('Idempotent-Replayed');
    $second = $this->withToken($token)->withHeader('Idempotency-Key', 'bg-1')->postJson($url, $body)
        ->assertStatus(202)->assertHeader('Idempotent-Replayed', 'true');

    expect($second->json('comment.id'))->toBe($first->json('comment.id'))
        ->and(PostTargetReply::withoutGlobalScopes()->where('is_ours', true)->count())->toBe(1);
    Bus::assertDispatchedTimes(SendReply::class, 1);
});

test('a possibly-sent failure is replayed, not re-sent', function (): void {
    [, $workspace, $token] = issuedKey('write');
    $seed = commentsApiSeed($workspace);
    commentsApiConnector()->shouldReceive('postReply')->once()->andReturn(ReplyPostResult::failed('timeout'));
    $url = "/api/v1/comments/{$seed['comment']->id}/replies";

    $first = $this->withToken($token)->withHeader('Idempotency-Key', 'fail-1')->postJson($url, ['text' => 'hi'])
        ->assertStatus(502)->assertJsonPath('status', 'failed');

    expect($first->json('message'))->toContain('check the thread');

    $this->withToken($token)->withHeader('Idempotency-Key', 'fail-1')->postJson($url, ['text' => 'hi'])
        ->assertStatus(502)->assertHeader('Idempotent-Replayed', 'true');
});

test('a reply the platform accepted but we could not save is stored and replayed, not re-sent', function (): void {
    Exceptions::fake();
    [, $workspace, $token] = issuedKey('write');
    $seed = commentsApiSeed($workspace);
    commentsApiConnector()->shouldReceive('postReply')->once()->andReturn(ReplyPostResult::ok('x-mine'));
    PostTargetReply::creating(fn (): never => throw new RuntimeException('database blip'));
    $url = "/api/v1/comments/{$seed['comment']->id}/replies";

    $first = $this->withToken($token)->withHeader('Idempotency-Key', 'saved-1')->postJson($url, ['text' => 'hi'])
        ->assertStatus(502)->assertJsonPath('status', 'failed');

    expect($first->json('message'))->toContain('check the thread');

    $this->withToken($token)->withHeader('Idempotency-Key', 'saved-1')->postJson($url, ['text' => 'hi'])
        ->assertStatus(502)->assertHeader('Idempotent-Replayed', 'true');

    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'database blip');
});

test('rate-limited reply releases the key', function (): void {
    [, $workspace, $token] = issuedKey('write');
    $seed = commentsApiSeed($workspace);
    commentsApiConnector()->shouldReceive('postReply')->twice()->andReturn(ReplyPostResult::rateLimited('slow down'));
    $url = "/api/v1/comments/{$seed['comment']->id}/replies";

    $this->withToken($token)->withHeader('Idempotency-Key', 'rl-1')->postJson($url, ['text' => 'hi'])
        ->assertStatus(429)->assertJson(['status' => 'rate_limited', 'message' => 'slow down']);
    $this->withToken($token)->withHeader('Idempotency-Key', 'rl-1')->postJson($url, ['text' => 'hi'])
        ->assertStatus(429)->assertHeaderMissing('Idempotent-Replayed');

    expect(IdempotencyKey::query()->count())->toBe(0);
});

test('a validation failure releases the key', function (): void {
    [, $workspace, $token] = issuedKey('write');
    $seed = commentsApiSeed($workspace);
    commentsApiConnector()->shouldReceive('postReply')->never();

    $this->withToken($token)->withHeader('Idempotency-Key', 'v-1')->postJson("/api/v1/comments/{$seed['comment']->id}/replies", [])
        ->assertUnprocessable()->assertJsonValidationErrors('text');

    expect(IdempotencyKey::query()->count())->toBe(0);
});

test('read-scoped key cannot reply, like, delete, read or archive', function (): void {
    [, $workspace, $token] = issuedKey('read');
    $seed = commentsApiSeed($workspace);
    commentsApiConnector()->shouldReceive('postReply')->never();
    $id = $seed['comment']->id;

    $this->withToken($token)->postJson("/api/v1/comments/{$id}/replies", ['text' => 'hi'])->assertForbidden();
    $this->withToken($token)->postJson("/api/v1/comments/{$id}/like")->assertForbidden();
    $this->withToken($token)->deleteJson("/api/v1/comments/{$id}/like")->assertForbidden();
    $this->withToken($token)->deleteJson("/api/v1/comments/{$id}")->assertForbidden();
    $this->withToken($token)->postJson("/api/v1/comment-threads/{$id}/read")->assertForbidden();
    $this->withToken($token)->postJson("/api/v1/comment-threads/{$id}/archive")->assertForbidden();
    $this->withToken($token)->postJson('/api/v1/comment-threads/read-all')->assertForbidden();

    expect($seed['comment']->fresh()->read_at)->toBeNull();
});

test('like and unlike a comment', function (): void {
    [, $workspace, $token] = issuedKey('write');
    $seed = commentsApiSeed($workspace);
    $connector = commentsApiConnector();
    $connector->shouldReceive('likeReply')->once()->andReturn(ReplyActionResult::ok('like-1'));
    $connector->shouldReceive('unlikeReply')->once()->andReturn(ReplyActionResult::ok());
    $id = $seed['comment']->id;

    $this->withToken($token)->postJson("/api/v1/comments/{$id}/like")->assertOk()->assertJsonPath('comment.liked', true);
    expect($seed['comment']->fresh()->liked_at)->not->toBeNull();

    $this->withToken($token)->deleteJson("/api/v1/comments/{$id}/like")->assertOk()->assertJsonPath('comment.liked', false);
    expect($seed['comment']->fresh()->liked_at)->toBeNull();
});

test('deleting someone else comment is 403', function (): void {
    [, $workspace, $token] = issuedKey('write');
    $seed = commentsApiSeed($workspace);
    commentsApiConnector()->shouldReceive('deleteReply')->never();

    $this->withToken($token)->deleteJson("/api/v1/comments/{$seed['comment']->id}")->assertForbidden();

    expect($seed['comment']->fresh())->not->toBeNull();
});

test('deleting our own reply removes it', function (): void {
    [, $workspace, $token] = issuedKey('write');
    $seed = commentsApiSeed($workspace);
    $ours = commentsApiChild($seed['comment'], '902', ['is_ours' => true]);
    commentsApiConnector()->shouldReceive('deleteReply')->once()->andReturn(ReplyActionResult::ok());

    $this->withToken($token)->deleteJson("/api/v1/comments/{$ours->id}")->assertNoContent();

    expect(PostTargetReply::withoutGlobalScopes()->find($ours->id))->toBeNull();
});

test('engagement disabled returns 404', function (): void {
    config(['engagement.enabled' => false]);
    [, $workspace, $token] = issuedKey('write');
    $seed = commentsApiSeed($workspace);
    $id = $seed['comment']->id;

    $this->withToken($token)->getJson('/api/v1/comment-threads')->assertNotFound();
    $this->withToken($token)->getJson("/api/v1/comment-threads/{$id}")->assertNotFound();
    $this->withToken($token)->postJson("/api/v1/comments/{$id}/replies", ['text' => 'hi'])->assertNotFound();
    $this->withToken($token)->postJson('/api/v1/comment-threads/read-all')->assertNotFound()
        ->assertJsonPath('message', 'Comments are disabled on this instance.');
});

test('read and archive act on the whole thread', function (): void {
    [, $workspace, $token] = issuedKey('write');
    $seed = commentsApiSeed($workspace);
    $child = commentsApiChild($seed['comment'], '901');
    $other = commentsApiSeed($workspace, '800');

    $this->withToken($token)->postJson("/api/v1/comment-threads/{$child->id}/read")->assertNoContent();

    expect($seed['comment']->fresh()->read_at)->not->toBeNull()
        ->and($child->fresh()->read_at)->not->toBeNull()
        ->and($other['comment']->fresh()->read_at)->toBeNull();

    $this->withToken($token)->postJson("/api/v1/comment-threads/{$seed['comment']->id}/archive")->assertNoContent();

    expect($seed['comment']->fresh()->status)->toBe(ReplyStatus::Archived)
        ->and($child->fresh()->status)->toBe(ReplyStatus::Archived)
        ->and($other['comment']->fresh()->status)->toBe(ReplyStatus::Pending);

    $this->withToken($token)->getJson('/api/v1/comment-threads?status=archived')
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.archived', true);
});

test('read-all marks every matching comment read in this workspace only', function (): void {
    [, $workspace, $token] = issuedKey('write');
    $first = commentsApiSeed($workspace, '900');
    $second = commentsApiSeed($workspace, '800');
    $foreign = commentsApiSeed(Workspace::factory()->create(), '700');

    $this->withToken($token)->postJson("/api/v1/comment-threads/read-all?account_id={$first['account']->id}")
        ->assertOk()->assertJsonPath('marked', 1);

    expect($first['comment']->fresh()->read_at)->not->toBeNull()
        ->and($second['comment']->fresh()->read_at)->toBeNull();

    $this->withToken($token)->postJson('/api/v1/comment-threads/read-all')->assertOk()->assertJsonPath('marked', 1);

    expect($second['comment']->fresh()->read_at)->not->toBeNull()
        ->and($foreign['comment']->fresh()->read_at)->toBeNull();
});

test('openapi documents the comment endpoints with Idempotency-Key on writes', function (): void {
    $paths = $this->getJson('/api/v1/openapi.json')->json('paths');

    expect($paths)->toHaveKeys(['/comment-threads', '/comment-threads/{id}', '/comment-threads/read-all', '/comments/{id}/replies', '/comments/{id}/like', '/comments/{id}']);

    $replyParameters = collect($paths['/comments/{id}/replies']['post']['parameters'] ?? [])->pluck('name');
    $listParameters = collect($paths['/comment-threads']['get']['parameters'] ?? [])->pluck('name');

    expect($replyParameters)->toContain('Idempotency-Key')
        ->and($listParameters)->not->toContain('Idempotency-Key');
});

test('a fault while replying reaches Sentry without the reply text', function (): void {
    $events = collectSentryEvents();
    [, $workspace, $token] = issuedKey('write');
    $seed = commentsApiSeed($workspace);
    // Thrown inside the call, so its trace passes through the reply, as a real fault's would.
    commentsApiConnector()->shouldReceive('postReply')->andReturnUsing(fn () => throw new RuntimeException('The connector broke.'));
    // Built here, so the source lines Sentry sends with the trace can't contain it.
    $text = implode(' ', ['my', 'private', 'words']);

    $this->withToken($token)->postJson("/api/v1/comments/{$seed['comment']->id}/replies", ['text' => $text])
        ->assertServerError();

    expect($events)->not->toBeEmpty()
        ->and(implode("\n", $events->getArrayCopy()))->not->toContain($text);
});
