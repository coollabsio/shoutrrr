<?php

use App\Enums\EngagementStatus;
use App\Enums\Platform;
use App\Models\ConnectedAccount;
use App\Models\PostMedia;
use App\Models\PostTarget;
use App\Models\PostTargetReply;
use App\Services\Engagement\Connectors\LinkedInEngagementConnector;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;

function linkedinConnector(): LinkedInEngagementConnector
{
    return new LinkedInEngagementConnector(app(Factory::class));
}

function linkedinAccount(): ConnectedAccount
{
    return ConnectedAccount::factory()->create([
        'platform' => Platform::LinkedIn,
        'remote_account_id' => 'OWNER',
    ]);
}

test('fetchReplies parses comments and excludes the owner', function () {
    Http::fake([
        'api.linkedin.com/rest/socialActions/*' => Http::response([
            'elements' => [
                [
                    'actor' => 'urn:li:person:FAN1',
                    'commentUrn' => 'urn:li:comment:(urn:li:share:123,900)',
                    'created' => ['time' => 1_700_000_000_000],
                    'message' => ['text' => 'great post'],
                ],
                [
                    'actor' => 'urn:li:person:OWNER',
                    'commentUrn' => 'urn:li:comment:(urn:li:share:123,901)',
                    'created' => ['time' => 1_700_000_001_000],
                    'message' => ['text' => 'my own comment'],
                ],
            ],
        ]),
    ]);

    $target = PostTarget::factory()->create(['platform' => Platform::LinkedIn, 'remote_id' => 'urn:li:share:123']);

    $result = linkedinConnector()->fetchReplies(linkedinAccount(), $target, ['access_token' => 't'], null);

    expect($result->isOk())->toBeTrue();
    expect($result->replies)->toHaveCount(1);
    expect($result->replies[0]->remoteReplyId)->toBe('urn:li:comment:(urn:li:share:123,900)');
    expect($result->replies[0]->authorHandle)->toBe('FAN1');
    expect($result->replies[0]->parentRemoteId)->toBe('urn:li:share:123');
    expect($result->replies[0]->text)->toBe('great post');
});

test('fetchReplies treats 404 (no comments yet) as an empty result', function () {
    Http::fake(['api.linkedin.com/rest/socialActions/*' => Http::response(['message' => 'Not Found'], 404)]);

    $target = PostTarget::factory()->create(['platform' => Platform::LinkedIn, 'remote_id' => 'urn:li:share:123']);

    $result = linkedinConnector()->fetchReplies(linkedinAccount(), $target, ['access_token' => 't'], null);

    expect($result->isOk())->toBeTrue();
    expect($result->replies)->toHaveCount(0);
});

test('fetchReplies maps 403 (no permission) to unsupported', function () {
    Http::fake(['api.linkedin.com/rest/socialActions/*' => Http::response(['message' => 'Not enough permissions'], 403)]);

    $target = PostTarget::factory()->create(['platform' => Platform::LinkedIn, 'remote_id' => 'urn:li:share:123']);

    $result = linkedinConnector()->fetchReplies(linkedinAccount(), $target, ['access_token' => 't'], null);

    expect($result->status)->toBe(EngagementStatus::Unsupported);
});

test('fetchReplies drops comments at or before since', function () {
    Http::fake([
        'api.linkedin.com/rest/socialActions/*' => Http::response([
            'elements' => [[
                'actor' => 'urn:li:person:FAN1',
                'commentUrn' => 'urn:li:comment:(urn:li:share:123,900)',
                'created' => ['time' => 1_700_000_000_000],
                'message' => ['text' => 'old'],
            ]],
        ]),
    ]);

    $target = PostTarget::factory()->create(['platform' => Platform::LinkedIn, 'remote_id' => 'urn:li:share:123']);
    $since = CarbonImmutable::createFromTimestampMs(1_700_000_500_000);

    $result = linkedinConnector()->fetchReplies(linkedinAccount(), $target, ['access_token' => 't'], $since);

    expect($result->replies)->toHaveCount(0);
});

test('postReply creates a nested comment on the post', function () {
    Http::fake([
        'api.linkedin.com/rest/socialActions/*' => Http::response([
            'commentUrn' => 'urn:li:comment:(urn:li:share:123,999)',
        ]),
    ]);

    $parent = PostTargetReply::factory()->create([
        'platform' => Platform::LinkedIn,
        'remote_reply_id' => 'urn:li:comment:(urn:li:share:123,900)',
        'parent_remote_id' => 'urn:li:share:123',
    ]);

    $result = linkedinConnector()->postReply(linkedinAccount(), $parent, 'thanks!', ['access_token' => 't']);

    expect($result->isOk())->toBeTrue();
    expect($result->remoteReplyId)->toBe('urn:li:comment:(urn:li:share:123,999)');

    Http::assertSent(fn ($req) => str_contains($req->url(), '/comments')
        && $req['actor'] === 'urn:li:person:OWNER'
        && $req['object'] === 'urn:li:share:123'
        && $req['message']['text'] === 'thanks!'
        && $req['parentComment'] === 'urn:li:comment:(urn:li:share:123,900)');
});

test('postReply declines media (LinkedIn comments cannot carry attachments)', function () {
    Http::preventStrayRequests();

    $parent = PostTargetReply::factory()->create([
        'platform' => Platform::LinkedIn,
        'remote_reply_id' => 'urn:li:comment:(urn:li:share:123,900)',
        'parent_remote_id' => 'urn:li:share:123',
    ]);

    $result = linkedinConnector()->postReply(
        linkedinAccount(),
        $parent,
        'with pic',
        ['access_token' => 't'],
        [PostMedia::factory()->make()],
    );

    expect($result->status)->toBe(EngagementStatus::Failed);
});

function linkedinPageAccount(): ConnectedAccount
{
    return ConnectedAccount::factory()->linkedinPage()->create(['remote_account_id' => '2414183']);
}

test('fetchReplies filters the org actor for a page account', function () {
    Http::fake([
        'api.linkedin.com/rest/socialActions/*' => Http::response([
            'elements' => [
                [
                    'actor' => 'urn:li:person:FAN1',
                    'commentUrn' => 'urn:li:comment:(urn:li:share:123,900)',
                    'created' => ['time' => 1_700_000_000_000],
                    'message' => ['text' => 'nice'],
                ],
                [
                    'actor' => 'urn:li:organization:2414183',
                    'commentUrn' => 'urn:li:comment:(urn:li:share:123,901)',
                    'created' => ['time' => 1_700_000_001_000],
                    'message' => ['text' => 'our own comment'],
                ],
            ],
        ]),
    ]);

    $target = PostTarget::factory()->create(['platform' => Platform::LinkedIn, 'remote_id' => 'urn:li:share:123']);

    $result = linkedinConnector()->fetchReplies(linkedinPageAccount(), $target, ['access_token' => 't'], null);

    expect($result->replies)->toHaveCount(1)
        ->and($result->replies[0]->text)->toBe('nice');
});

test('postReply uses the org actor for a page account', function () {
    Http::fake(['api.linkedin.com/rest/socialActions/*' => Http::response(['commentUrn' => 'urn:li:comment:(urn:li:share:123,902)'], 201)]);

    $parent = PostTargetReply::factory()->create([
        'remote_reply_id' => 'urn:li:comment:(urn:li:share:123,900)',
        'parent_remote_id' => 'urn:li:share:123',
    ]);

    $result = linkedinConnector()->postReply(linkedinPageAccount(), $parent, 'thanks', ['access_token' => 't']);

    expect($result->isOk())->toBeTrue();
    Http::assertSent(fn ($req) => str_contains($req->url(), '/comments') && $req['actor'] === 'urn:li:organization:2414183');
});

test('postReply falls back to the v2 API when the versioned one refuses', function () {
    Http::fake([
        'api.linkedin.com/rest/socialActions/*' => Http::response(['message' => 'Not enough permissions'], 403),
        'api.linkedin.com/v2/socialActions/*' => Http::response(['$URN' => 'urn:li:comment:(urn:li:share:123,903)'], 201),
    ]);

    $parent = PostTargetReply::factory()->create([
        'remote_reply_id' => 'urn:li:share:123',
        'parent_remote_id' => 'urn:li:share:123',
    ]);

    $result = linkedinConnector()->postReply(linkedinAccount(), $parent, 'thanks', ['access_token' => 't']);

    expect($result->isOk())->toBeTrue()
        ->and($result->remoteReplyId)->toBe('urn:li:comment:(urn:li:share:123,903)');
});

test('deleteReply falls back to the v2 API when the versioned one refuses', function () {
    Http::fake([
        'api.linkedin.com/rest/socialActions/*' => Http::response([], 403),
        'api.linkedin.com/v2/socialActions/*' => Http::response([], 204),
    ]);

    $reply = PostTargetReply::factory()->create([
        'remote_reply_id' => 'urn:li:comment:(urn:li:share:123,900)',
        'parent_remote_id' => 'urn:li:share:123',
    ]);

    expect(linkedinConnector()->deleteReply(linkedinAccount(), $reply, ['access_token' => 't'])->isOk())->toBeTrue();
    Http::assertSent(fn ($req) => str_contains($req->url(), '/v2/socialActions/') && str_contains($req->url(), '?actor='));
});

test('likeReply uses the org actor for a page account', function () {
    Http::fake(['api.linkedin.com/rest/socialActions/*' => Http::response([], 201)]);

    $reply = PostTargetReply::factory()->create(['remote_reply_id' => 'urn:li:comment:(urn:li:share:123,900)']);

    linkedinConnector()->likeReply(linkedinPageAccount(), $reply, ['access_token' => 't']);

    Http::assertSent(fn ($req) => str_contains($req->url(), '/likes') && $req['actor'] === 'urn:li:organization:2414183');
});

test('unlikeReply uses the org actor for a page account', function () {
    Http::fake(['api.linkedin.com/rest/socialActions/*' => Http::response([], 204)]);

    $reply = PostTargetReply::factory()->create(['remote_reply_id' => 'urn:li:comment:(urn:li:share:123,900)']);

    linkedinConnector()->unlikeReply(linkedinPageAccount(), $reply, null, ['access_token' => 't']);

    // The actor is the trailing (rawurlencoded) segment of the DELETE URL path.
    Http::assertSent(fn ($req) => str_contains($req->url(), '/likes/')
        && str_contains($req->url(), rawurlencode('urn:li:organization:2414183')));
});

test('deleteReply uses the org actor for a page account', function () {
    Http::fake(['api.linkedin.com/rest/socialActions/*' => Http::response([], 204)]);

    $reply = PostTargetReply::factory()->create([
        'remote_reply_id' => 'urn:li:comment:(urn:li:share:123,900)',
        'parent_remote_id' => 'urn:li:share:123',
    ]);

    linkedinConnector()->deleteReply(linkedinPageAccount(), $reply, ['access_token' => 't']);

    Http::assertSent(fn ($req) => str_contains($req->url(), '/comments/') && $req['actor'] === 'urn:li:organization:2414183');
});

test('postReply comments directly on a post without a parentComment', function () {
    Http::fake(['api.linkedin.com/rest/socialActions/*' => Http::response(['commentUrn' => 'urn:li:comment:(urn:li:share:123,999)'], 201)]);

    $parent = (new PostTargetReply)->forceFill([
        'remote_reply_id' => 'urn:li:share:123',
        'parent_remote_id' => 'urn:li:share:123',
    ]);

    expect(linkedinConnector()->postReply(linkedinAccount(), $parent, 'link', ['access_token' => 't'])->isOk())->toBeTrue();

    Http::assertSent(fn ($req) => $req['object'] === 'urn:li:share:123' && ! isset($req['parentComment']));
});
