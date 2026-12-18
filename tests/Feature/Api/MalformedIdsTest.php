<?php

declare(strict_types=1);

use App\Enums\Platform;
use App\Models\AccountSet;
use App\Models\ConnectedAccount;
use App\Models\Conversation;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\PostTargetReply;
use Illuminate\Pagination\Cursor;

/*
 * Postgres refuses a malformed id compared with a uuid column, which used to be
 * a 500. SQLite doesn't, so these tests also check that no query binds the id.
 */

test('a malformed id in the path is a 404', function (string $method, string $path, string $message): void {
    [, $workspace, $token] = issuedKey();
    $post = Post::factory()->create(['workspace_id' => $workspace->id]);
    $queries = queriesBinding('not-a-uuid');

    $this->withToken($token)
        ->json($method, '/api/v1/'.str_replace('{post}', $post->id, $path), ['base_text' => 'x', 'destination' => ['kind' => 'all']])
        ->assertNotFound()
        ->assertJsonPath('message', $message);

    expect($queries->getArrayCopy())->toBe([]);
})->with([
    'show a post' => ['GET', 'posts/not-a-uuid', 'No post with that id exists in this workspace.'],
    'check a post' => ['GET', 'posts/not-a-uuid/check', 'No post with that id exists in this workspace.'],
    'post metrics' => ['GET', 'posts/not-a-uuid/metrics', 'No post with that id exists in this workspace.'],
    'update a post' => ['PATCH', 'posts/not-a-uuid', 'No post with that id exists in this workspace.'],
    'delete a post' => ['DELETE', 'posts/not-a-uuid', 'No post with that id exists in this workspace.'],
    'schedule a post' => ['POST', 'posts/not-a-uuid/schedule', 'No post with that id exists in this workspace.'],
    'queue a post' => ['POST', 'posts/not-a-uuid/queue', 'No post with that id exists in this workspace.'],
    'publish a post' => ['POST', 'posts/not-a-uuid/publish', 'No post with that id exists in this workspace.'],
    'retry a target of an unknown post' => ['POST', 'posts/not-a-uuid/targets/not-a-uuid/retry', 'No post with that id exists in this workspace.'],
    'retry an unknown target' => ['POST', 'posts/{post}/targets/not-a-uuid/retry', 'No such target on that post.'],
    'list shares' => ['GET', 'posts/not-a-uuid/shares', 'No post with that id exists in this workspace.'],
    'create a share' => ['POST', 'posts/not-a-uuid/shares', 'No post with that id exists in this workspace.'],
    'delete an unknown share' => ['DELETE', 'posts/{post}/shares/not-a-uuid', 'No share with that id exists for this post.'],
    'delete media' => ['DELETE', 'media/not-a-uuid', 'No media with that id exists in this workspace.'],
    'show a comment thread' => ['GET', 'comment-threads/not-a-uuid', 'No comment with that id exists in this workspace.'],
    'reply to a comment' => ['POST', 'comments/not-a-uuid/replies', 'No comment with that id exists in this workspace.'],
    'read a conversation' => ['GET', 'conversations/not-a-uuid/messages', 'No conversation with that id exists in this workspace.'],
    'show a webhook' => ['GET', 'webhooks/not-a-uuid', 'No webhook with that id exists in this workspace.'],
    'update an account set' => ['PATCH', 'account-sets/not-a-uuid', 'No account set with that id exists in this workspace.'],
    'delete an account set' => ['DELETE', 'account-sets/not-a-uuid', 'No account set with that id exists in this workspace.'],
]);

test('a malformed id in a post body is a 422 on its field', function (array $body, string $field): void {
    [, $workspace, $token] = issuedKey();
    $post = Post::factory()->create(['workspace_id' => $workspace->id]);
    $queries = queriesBinding('not-a-uuid');
    $body = ['base_text' => 'x', 'destination' => ['kind' => 'all'], ...$body];
    $errors = [$field => ["The {$field} field must be a valid UUID."]];

    $this->withToken($token)->postJson('/api/v1/posts', $body)->assertUnprocessable()->assertJsonPath('errors', $errors);
    $this->withToken($token)->patchJson("/api/v1/posts/{$post->id}", $body)->assertUnprocessable()->assertJsonPath('errors', $errors);

    expect($queries->getArrayCopy())->toBe([])
        ->and(Post::query()->count())->toBe(1);
})->with([
    'one account' => [['destination' => ['kind' => 'account', 'id' => 'not-a-uuid']], 'destination.id'],
    'an account set' => [['destination' => ['kind' => 'set', 'id' => 'not-a-uuid']], 'destination.id'],
    'a target' => [['targets' => [['connected_account_id' => 'not-a-uuid']]], 'targets.0.connected_account_id'],
    'an override media id' => [
        ['targets' => [['connected_account_id' => '0199a1b2-0000-7000-8000-000000000000', 'content_override' => ['text' => 'y', 'media_ids' => ['not-a-uuid']]]]],
        'targets.0.content_override.media_ids.0',
    ],
    'a media id' => [['media_ids' => ['not-a-uuid']], 'media_ids.0'],
]);

test('a malformed account id in an account set is a 422', function (): void {
    [, $workspace, $token] = issuedKey();
    $set = AccountSet::factory()->create(['workspace_id' => $workspace->id, 'name' => 'Before']);
    $queries = queriesBinding('not-a-uuid');
    $body = ['name' => 'After', 'connected_account_ids' => ['not-a-uuid']];
    $errors = ['connected_account_ids.0' => ['The connected_account_ids.0 field must be a valid UUID.']];

    $this->withToken($token)->postJson('/api/v1/account-sets', $body)->assertUnprocessable()->assertJsonPath('errors', $errors);
    $this->withToken($token)->patchJson("/api/v1/account-sets/{$set->id}", $body)->assertUnprocessable()->assertJsonPath('errors', $errors);

    expect($queries->getArrayCopy())->toBe([])
        ->and(AccountSet::query()->pluck('name')->all())->toBe(['Before']);
});

test('a destination of all accounts ignores its id', function (): void {
    [, $workspace, $token] = issuedKey();
    $account = ConnectedAccount::factory()->create(['workspace_id' => $workspace->id]);

    $this->withToken($token)
        ->postJson('/api/v1/posts', ['base_text' => 'x', 'destination' => ['kind' => 'all', 'id' => 'all']])
        ->assertCreated()
        ->assertJsonPath('post.targets.0.connected_account_id', $account->id);
});

test('a malformed media id on a reply or message is a 422', function (): void {
    [, $workspace, $token] = issuedKey();
    $account = ConnectedAccount::factory()->create(['workspace_id' => $workspace->id, 'platform' => Platform::X]);
    $target = PostTarget::factory()->for(Post::factory()->create(['workspace_id' => $workspace->id]))->for($account, 'account')->create(['platform' => Platform::X]);
    $comment = PostTargetReply::factory()->for($target, 'target')->create(['workspace_id' => $workspace->id, 'platform' => Platform::X]);
    $conversation = Conversation::factory()->create(['workspace_id' => $workspace->id, 'connected_account_id' => $account->id, 'platform' => Platform::X]);
    $queries = queriesBinding('not-a-uuid');

    foreach (["comments/{$comment->id}/replies", "conversations/{$conversation->id}/messages"] as $path) {
        $this->withToken($token)
            ->postJson("/api/v1/{$path}", ['text' => 'hi', 'media_ids' => ['not-a-uuid']])
            ->assertUnprocessable()
            ->assertJsonPath('errors', ['media_ids.0' => ['The media_ids.0 field must be a valid UUID.']]);
    }

    expect($queries->getArrayCopy())->toBe([]);
});

test('a malformed account filter is a 422', function (string $path): void {
    [, , $token] = issuedKey();
    $queries = queriesBinding('not-a-uuid');

    $this->withToken($token)->getJson("/api/v1/{$path}?account_id=not-a-uuid")
        ->assertUnprocessable()
        ->assertJsonPath('errors', ['account_id' => ['The account id field must be a valid UUID.']]);

    expect($queries->getArrayCopy())->toBe([]);
})->with(['analytics/accounts', 'analytics/posts', 'analytics/best-times', 'comment-threads', 'conversations']);

test('a list refuses a cursor it did not issue', function (string $path): void {
    [, $workspace, $token] = issuedKey();
    $post = Post::factory()->create(['workspace_id' => $workspace->id]);
    $path = '/api/v1/'.str_replace('{post}', $post->id, $path);
    $queries = queriesBinding('not-a-uuid');

    $cursors = [
        'not-a-cursor',
        (new Cursor(['id' => 'not-a-uuid']))->encode(),
        (new Cursor(['name' => 'x']))->encode(),
    ];

    foreach ($cursors as $cursor) {
        $this->withToken($token)->getJson("{$path}?cursor={$cursor}")
            ->assertUnprocessable()
            ->assertJsonPath('errors', ['cursor' => ['This cursor was not issued by this list.']]);
    }

    $this->withToken($token)->getJson("{$path}?cursor=")->assertOk();

    expect($queries->getArrayCopy())->toBe([]);
})->with(['posts', 'connected-accounts', 'account-sets', 'posts/{post}/shares']);
