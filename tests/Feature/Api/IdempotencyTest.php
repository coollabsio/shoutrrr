<?php

use App\Enums\PostStatus;
use App\Http\Middleware\IdempotentRequests;
use App\Models\ApiKey;
use App\Models\IdempotencyKey;
use App\Models\Post;
use App\Services\Api\ApiKeyManager;
use App\Services\Api\IdempotencyStore;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

function draftPayload(string $text = 'hi'): array
{
    return ['base_text' => $text, 'destination' => ['kind' => 'all']];
}

test('a repeated create with the same key replays and creates one post', function (): void {
    [, , $token] = issuedKey();

    $first = $this->withToken($token)->withHeader('Idempotency-Key', 'k1')
        ->postJson('/api/v1/posts', draftPayload())
        ->assertCreated()
        ->assertHeaderMissing('Idempotent-Replayed');

    $second = $this->withToken($token)->withHeader('Idempotency-Key', 'k1')
        ->postJson('/api/v1/posts', draftPayload())
        ->assertCreated()
        ->assertHeader('Idempotent-Replayed', 'true');

    expect($second->json('post.id'))->toBe($first->json('post.id'))
        ->and(Post::query()->count())->toBe(1);
});

test('requests without the header are unaffected', function (): void {
    [, , $token] = issuedKey();

    $this->withToken($token)->postJson('/api/v1/posts', draftPayload())->assertCreated();
    $this->withToken($token)->postJson('/api/v1/posts', draftPayload())->assertCreated();

    expect(Post::query()->count())->toBe(2)
        ->and(IdempotencyKey::query()->count())->toBe(0);
});

test('reusing a key with a different body returns 422', function (): void {
    [, , $token] = issuedKey();

    $this->withToken($token)->withHeader('Idempotency-Key', 'k1')->postJson('/api/v1/posts', draftPayload('a'))->assertCreated();
    $this->withToken($token)->withHeader('Idempotency-Key', 'k1')->postJson('/api/v1/posts', draftPayload('b'))
        ->assertStatus(422)
        ->assertJsonPath('message', 'Idempotency-Key was already used with a different request.');

    expect(Post::query()->count())->toBe(1);
});

test('an invalid key is rejected', function (): void {
    [, , $token] = issuedKey();

    $this->withToken($token)->withHeader('Idempotency-Key', str_repeat('a', 256))
        ->postJson('/api/v1/posts', draftPayload())
        ->assertStatus(422)
        ->assertJsonPath('message', 'The Idempotency-Key header must be 1-255 visible ASCII characters.');
});

test('an in-flight key returns 409', function (): void {
    [, , $token] = issuedKey();
    $apiKey = ApiKey::query()->firstOrFail();
    IdempotencyKey::query()->create([
        'scope' => "api_key:{$apiKey->id}",
        'key' => 'k1',
        'method' => 'POST',
        'path' => 'api/v1/posts',
        'request_hash' => IdempotencyStore::hashRequest('POST', 'api/v1/posts', draftPayload()),
        'state' => 'in_flight',
        'expires_at' => now()->addDay(),
    ]);

    $this->withToken($token)->withHeader('Idempotency-Key', 'k1')->postJson('/api/v1/posts', draftPayload())
        ->assertStatus(409)
        ->assertHeader('Retry-After', '1')
        ->assertJsonPath('message', 'A request with this Idempotency-Key is still in progress.');

    expect(Post::query()->count())->toBe(0);
});

test('a 5xx releases the key', function (): void {
    Context::addHidden('api_key_id', 'key-1');
    $request = Request::create('/api/v1/posts', 'POST', ['a' => 1]);
    $request->headers->set('Idempotency-Key', 'k1');

    $response = app(IdempotentRequests::class)->handle($request, fn () => response('boom', 500));

    expect($response->getStatusCode())->toBe(500)
        ->and(IdempotencyKey::query()->count())->toBe(0);
});

test('an exception releases the key and is rethrown', function (): void {
    Context::addHidden('api_key_id', 'key-1');
    $request = Request::create('/api/v1/posts', 'POST', ['a' => 1]);
    $request->headers->set('Idempotency-Key', 'k1');

    expect(fn () => app(IdempotentRequests::class)->handle($request, fn () => throw new RuntimeException('x')))
        ->toThrow(RuntimeException::class);
    expect(IdempotencyKey::query()->count())->toBe(0);
});

test('a 4xx response is stored and replayed', function (): void {
    [, , $token] = issuedKey();
    $foreign = Post::factory()->create();

    $this->withToken($token)->withHeader('Idempotency-Key', 'k1')->deleteJson("/api/v1/posts/{$foreign->id}")->assertNotFound();
    $this->withToken($token)->withHeader('Idempotency-Key', 'k1')->deleteJson("/api/v1/posts/{$foreign->id}")
        ->assertNotFound()
        ->assertHeader('Idempotent-Replayed', 'true');
});

test('keys are scoped per API key', function (): void {
    [$user, $workspace, $token] = issuedKey();
    [, $secondToken] = app(ApiKeyManager::class)->issue($workspace, $user, 'second', 'write', null);

    $this->withToken($token)->withHeader('Idempotency-Key', 'shared')->postJson('/api/v1/posts', draftPayload())->assertCreated();
    app('auth')->forgetGuards();
    $this->withToken($secondToken)->withHeader('Idempotency-Key', 'shared')->postJson('/api/v1/posts', draftPayload())
        ->assertCreated()
        ->assertHeaderMissing('Idempotent-Replayed');

    expect(Post::query()->count())->toBe(2);
});

test('a revoked key cannot replay', function (): void {
    [, , $token] = issuedKey();
    $this->withToken($token)->withHeader('Idempotency-Key', 'k1')->postJson('/api/v1/posts', draftPayload())->assertCreated();

    app(ApiKeyManager::class)->revoke(ApiKey::query()->firstOrFail());
    app('auth')->forgetGuards();

    $this->withToken($token)->withHeader('Idempotency-Key', 'k1')->postJson('/api/v1/posts', draftPayload())->assertUnauthorized();
});

test('multipart uploads hash file contents', function (): void {
    Storage::fake();
    [, , $token] = issuedKey();

    $this->withToken($token)->withHeader('Idempotency-Key', 'img')
        ->post('/api/v1/media', ['file' => UploadedFile::fake()->createWithContent('a.png', transparentPng(4, 4))], ['Accept' => 'application/json'])
        ->assertCreated();

    $this->withToken($token)->withHeader('Idempotency-Key', 'img')
        ->post('/api/v1/media', ['file' => UploadedFile::fake()->createWithContent('a.png', transparentPng(8, 8))], ['Accept' => 'application/json'])
        ->assertStatus(422);
});

test('expired keys are treated as absent', function (): void {
    [, , $token] = issuedKey();
    $this->withToken($token)->withHeader('Idempotency-Key', 'k1')->postJson('/api/v1/posts', draftPayload())->assertCreated();

    $this->travel(25)->hours();

    $this->withToken($token)->withHeader('Idempotency-Key', 'k1')->postJson('/api/v1/posts', draftPayload())
        ->assertCreated()
        ->assertHeaderMissing('Idempotent-Replayed');
    expect(Post::query()->count())->toBe(2);
});

test('expired keys are pruned', function (): void {
    IdempotencyKey::query()->create([
        'scope' => 'api_key:x', 'key' => 'old', 'method' => 'POST', 'path' => 'api/v1/posts',
        'request_hash' => str_repeat('a', 64), 'state' => 'completed', 'expires_at' => now()->subMinute(),
    ]);
    IdempotencyKey::query()->create([
        'scope' => 'api_key:x', 'key' => 'fresh', 'method' => 'POST', 'path' => 'api/v1/posts',
        'request_hash' => str_repeat('a', 64), 'state' => 'completed', 'expires_at' => now()->addHour(),
    ]);

    $this->artisan('shoutrrr:prune-idempotency-keys')->assertSuccessful();

    expect(IdempotencyKey::query()->pluck('key')->all())->toBe(['fresh']);
});

test('an in-flight key abandoned past its lease is reclaimed', function (): void {
    [, , $token] = issuedKey();
    $apiKey = ApiKey::query()->firstOrFail();
    IdempotencyKey::query()->create([
        'scope' => "api_key:{$apiKey->id}",
        'key' => 'crashed',
        'method' => 'POST',
        'path' => 'api/v1/posts',
        'request_hash' => IdempotencyStore::hashRequest('POST', 'api/v1/posts', draftPayload()),
        'state' => 'in_flight',
        'expires_at' => now()->addDay(),
    ]);

    $this->travel(IdempotencyStore::IN_FLIGHT_LEASE_MINUTES + 1)->minutes();

    $this->withToken($token)->withHeader('Idempotency-Key', 'crashed')->postJson('/api/v1/posts', draftPayload())
        ->assertCreated();

    expect(Post::query()->count())->toBe(1)
        ->and(IdempotencyKey::query()->sole()->state)->toBe('completed');
});

test('share link creation never stores the secret link for replay', function (): void {
    [, $workspace, $token] = issuedKey();
    $post = Post::factory()->for($workspace)->create();

    $url = $this->withToken($token)->withHeader('Idempotency-Key', 'share-1')
        ->postJson("/api/v1/posts/{$post->id}/shares")
        ->assertCreated()
        ->json('url');

    expect(IdempotencyKey::query()->get()->filter(fn (IdempotencyKey $row): bool => str_contains((string) $row->response_body, basename((string) $url))))->toBeEmpty()
        ->and(IdempotencyKey::query()->count())->toBe(0);
});

test('a refused post action releases its key, so the same key works once the post is fixed', function (): void {
    Queue::fake();
    [$user, $workspace, $token] = issuedKey();
    $post = Post::factory()->for($workspace)->create(['author_id' => $user->id, 'status' => PostStatus::Draft]);

    $this->withToken($token)->withHeader('Idempotency-Key', 'publish-1')
        ->postJson("/api/v1/posts/{$post->id}/publish")
        ->assertStatus(422)
        ->assertJsonPath('issues', ['no_targets']);

    addPublishableTarget($post);

    $this->withToken($token)->withHeader('Idempotency-Key', 'publish-1')
        ->postJson("/api/v1/posts/{$post->id}/publish")
        ->assertStatus(202)
        ->assertHeaderMissing('Idempotent-Replayed');
    $this->withToken($token)->withHeader('Idempotency-Key', 'publish-1')
        ->postJson("/api/v1/posts/{$post->id}/publish")
        ->assertStatus(202)
        ->assertHeader('Idempotent-Replayed', 'true');
});
