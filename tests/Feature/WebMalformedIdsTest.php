<?php

declare(strict_types=1);

use App\Enums\InstanceRole;
use App\Enums\Platform;
use App\Models\AccountSet;
use App\Models\ConnectedAccount;
use App\Models\Conversation;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\PostTargetReply;
use App\Models\Webhook;
use App\Models\Workspace;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * The web side of tests/Feature/Api/MalformedIdsTest.php. Postgres refuses a
 * malformed id compared with a uuid column, which was a 500 there; SQLite and
 * MySQL just find nothing. So these tests check that no query binds the id.
 */

/**
 * Act as the owner of a workspace, and of the instance, that has one of each
 * thing a web route looks up by id.
 *
 * @return array{workspace: Workspace, post: Post, account: ConnectedAccount, account_set: AccountSet, reply: PostTargetReply, conversation: Conversation, webhook: Webhook}
 */
function webMalformedIdsFixtures(): array
{
    [$user, $workspace] = ownerActingIn();
    $user->forceFill(['instance_role' => InstanceRole::Owner])->save();
    config(['services.klipy.key' => 'test-key']);
    $post = Post::factory()->create(['workspace_id' => $workspace->id]);
    $account = ConnectedAccount::factory()->create(['workspace_id' => $workspace->id, 'platform' => Platform::X]);
    $target = PostTarget::factory()->for($post)->for($account, 'account')->create(['platform' => Platform::X]);

    return [
        'workspace' => $workspace,
        'post' => $post,
        'account' => $account,
        'account_set' => AccountSet::factory()->create(['workspace_id' => $workspace->id]),
        'reply' => PostTargetReply::factory()->for($target, 'target')->create(['workspace_id' => $workspace->id, 'platform' => Platform::X]),
        'conversation' => Conversation::factory()->create(['workspace_id' => $workspace->id, 'connected_account_id' => $account->id, 'platform' => Platform::X]),
        'webhook' => Webhook::factory()->for($workspace)->create(),
    ];
}

/** @param  array<string, mixed>  $fixtures */
function webMalformedIdsPath(string $path, array $fixtures): string
{
    return preg_replace_callback('/\{(\w+)\}/', fn (array $match): string => $fixtures[$match[1]]->id, $path);
}

test('a malformed id in the path of a web route is a 404', function (string $method, string $path): void {
    $fixtures = webMalformedIdsFixtures();
    $queries = queriesBinding('not-a-uuid');

    $this->json($method, webMalformedIdsPath($path, $fixtures))->assertNotFound();

    expect($queries->getArrayCopy())->toBe([]);
})->with([
    'a post' => ['GET', '/posts/not-a-uuid'],
    'an account set' => ['DELETE', '/account-sets/not-a-uuid'],
    'an account' => ['DELETE', '/accounts/not-a-uuid'],
    'a target' => ['POST', '/posts/{post}/targets/not-a-uuid/retry'],
    'a comment' => ['POST', '/engagement/not-a-uuid/read'],
    'media of a post' => ['DELETE', '/posts/{post}/media/not-a-uuid'],
    'media' => ['GET', '/media/not-a-uuid/raw'],
    'a conversation' => ['POST', '/messages/not-a-uuid/read'],
    'a notification' => ['POST', '/notifications/not-a-uuid/read'],
    'a share' => ['DELETE', '/posts/{post}/shares/not-a-uuid'],
    'a social login' => ['DELETE', '/settings/connections/not-a-uuid'],
    'an instance owner' => ['DELETE', '/settings/instance/admins/not-a-uuid'],
    'a workspace budget' => ['PUT', '/settings/instance/usage/workspaces/not-a-uuid/budget'],
    'a connected agent' => ['DELETE', '/settings/workspace/agents/not-a-uuid'],
    'an API key' => ['DELETE', '/settings/workspace/api-keys/not-a-uuid'],
    'an invitation' => ['DELETE', '/settings/workspace/invitations/not-a-uuid'],
    'an invitation to accept' => ['POST', '/workspace-invitations/not-a-uuid/accept'],
    'a member' => ['DELETE', '/settings/workspace/members/not-a-uuid'],
    'a webhook' => ['DELETE', '/settings/workspace/webhooks/not-a-uuid'],
    'a delivery' => ['POST', '/settings/workspace/webhooks/{webhook}/deliveries/not-a-uuid/resend'],
    'a sync pipeline' => ['DELETE', '/sync/not-a-uuid'],
    'a mention' => ['DELETE', '/workspace-mentions/not-a-uuid'],
    'a workspace' => ['DELETE', '/workspaces/not-a-uuid'],
]);

test('a malformed id in the fields of a web form is a 422 on its field', function (string $method, string $path, array $body, string $field): void {
    $fixtures = webMalformedIdsFixtures();
    $queries = queriesBinding('not-a-uuid');

    $this->json($method, webMalformedIdsPath($path, $fixtures), $body)->assertUnprocessable()->assertJsonValidationErrors([$field]);

    expect($queries->getArrayCopy())->toBe([]);
})->with(function (): array {
    $gif = ['catalog' => 'gif', 'slug' => 'happy-dance-991', 'variants' => [['url' => 'https://static.klipy.com/ok.gif', 'mime' => 'image/gif', 'width' => 320, 'height' => 240]], 'media_ids' => ['not-a-uuid']];
    $set = ['name' => 'Set', 'connected_account_ids' => ['not-a-uuid']];
    $draft = ['segments' => ['x'], 'destination' => ['kind' => 'all']];
    $sync = ['name' => 'Sync', 'source_connected_account_id' => 'not-a-uuid', 'destination_connected_account_ids' => ['not-a-uuid']];

    return [
        'a GIF on a post' => ['POST', '/posts/{post}/gifs', $gif, 'media_ids.0'],
        'a GIF on a comment' => ['POST', '/engagement/{reply}/gifs', $gif, 'media_ids.0'],
        'a GIF in a conversation' => ['POST', '/messages/{conversation}/gifs', $gif, 'media_ids.0'],
        'a new account set' => ['POST', '/account-sets', $set, 'connected_account_ids.0'],
        'an account set' => ['PUT', '/account-sets/{account_set}', $set, 'connected_account_ids.0'],
        'a comment reply' => ['POST', '/engagement/{reply}/reply', ['text' => 'hi', 'media' => ['not-a-uuid']], 'media.0'],
        'a message' => ['POST', '/messages/{conversation}/reply', ['text' => 'hi', 'media' => ['not-a-uuid']], 'media.0'],
        'a new sync pipeline' => ['POST', '/sync', $sync, 'source_connected_account_id'],
        'a new owner' => ['POST', '/workspaces/{workspace}/transfer', ['membership_id' => 'not-a-uuid'], 'membership_id'],
        'a new draft for an account' => ['POST', '/posts', [...$draft, 'destination' => ['kind' => 'account', 'id' => 'not-a-uuid']], 'destination.id'],
        'a new draft for an account set' => ['POST', '/posts', [...$draft, 'destination' => ['kind' => 'set', 'id' => 'not-a-uuid']], 'destination.id'],
        'a new draft for accounts' => ['POST', '/posts', [...$draft, 'destination' => ['kind' => 'accounts', 'ids' => ['not-a-uuid']]], 'destination.ids.0'],
        'a new draft with placed media' => ['POST', '/posts', [...$draft, 'placements' => [['media_id' => 'not-a-uuid', 'segment_ref' => 's0', 'position' => 0]]], 'placements.0.media_id'],
        'a draft with media' => ['PUT', '/posts/{post}', [...$draft, 'media_ids' => ['not-a-uuid']], 'media_ids.0'],
        'a draft with a target' => ['PUT', '/posts/{post}', [...$draft, 'targets' => [['connected_account_id' => 'not-a-uuid']]], 'targets.0.connected_account_id'],
        'a draft with media of a target' => ['PUT', '/posts/{post}', [...$draft, 'targets' => [['connected_account_id' => '0199a1b2-0000-7000-8000-000000000000', 'content_override' => ['media_ids' => ['not-a-uuid']]]]], 'targets.0.content_override.media_ids.0'],
    ];
});

test('a malformed id in a web filter finds nothing', function (string $path, ?string $deferred): void {
    $fixtures = webMalformedIdsFixtures();
    $queries = queriesBinding('not-a-uuid');

    $page = $this->get(webMalformedIdsPath($path, $fixtures))->assertOk();

    if ($deferred !== null) {
        $page->assertInertia(fn (Assert $inertia): Assert => $inertia->reloadOnly($deferred));
    }
    expect($queries->getArrayCopy())->toBe([]);
})->with([
    'posts by account set' => ['/posts?set=not-a-uuid', 'posts'],
    'comments by account' => ['/engagement?account=not-a-uuid', 'replies'],
    'comments by target' => ['/engagement?target=not-a-uuid', 'replies'],
    'comments by post' => ['/engagement?post=not-a-uuid', 'replies'],
    'usage by workspace' => ['/settings/instance/usage?workspace=not-a-uuid', null],
    'a delivery' => ['/settings/workspace/webhooks?webhook={webhook}&delivery=not-a-uuid', null],
]);

test('switching to a malformed workspace id is refused like a workspace of someone else', function (): void {
    webMalformedIdsFixtures();
    $queries = queriesBinding('not-a-uuid');

    $this->post('/workspaces/switch', ['workspace_id' => 'not-a-uuid'])->assertSessionHasErrors(['workspace_id' => 'You do not have access to this workspace.']);

    expect($queries->getArrayCopy())->toBe([]);
});
