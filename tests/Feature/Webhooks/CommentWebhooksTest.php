<?php

declare(strict_types=1);

use App\Dto\Engagement\FetchedReply;
use App\Dto\Engagement\ReplyFetchResult;
use App\Enums\Platform;
use App\Events\CommentReceived;
use App\Jobs\DeliverWebhook;
use App\Models\ConnectedAccount;
use App\Models\Post;
use App\Models\PostMedia;
use App\Models\PostTarget;
use App\Models\PostTargetReply;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Models\Workspace;
use App\Notifications\NewRepliesNotification;
use App\Services\Engagement\ReplyPersister;
use App\Services\Webhooks\WebhookDispatcher;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    Notification::fake();
    Queue::fake([DeliverWebhook::class]);
});

/**
 * A published post on one account, in a workspace of its own.
 *
 * @param  array<string, mixed>  $account
 * @param  array<string, mixed>  $target
 */
function commentedTarget(Platform $platform = Platform::X, array $account = [], array $target = []): PostTarget
{
    $workspace = Workspace::factory()->create();

    return PostTarget::factory()->published()
        ->for(Post::factory()->for($workspace))
        ->for(ConnectedAccount::factory()->for($workspace)->create(['platform' => $platform, ...$account]), 'account')
        ->create(['platform' => $platform, 'remote_id' => 'root', 'remote_ids' => ['root'], ...$target]);
}

/** A webhook for everything, old enough to want any comment in these tests. */
function commentWebhook(PostTarget $target): Webhook
{
    return Webhook::factory()->create(['workspace_id' => $target->post->workspace_id, 'created_at' => now()->subDays(30)]);
}

function fetchedComment(string $id, string $parent = 'root', string $handle = 'fan', ?string $name = 'A Fan', ?CarbonImmutable $at = null): FetchedReply
{
    return new FetchedReply($id, null, $parent, $handle, $name, 'https://img.example/fan.jpg', "text of {$id}", $at ?? CarbonImmutable::now());
}

/** @return list<PostTargetReply> */
function importComments(PostTarget $target, FetchedReply ...$comments): array
{
    return app(ReplyPersister::class)->persist($target->fresh(), ReplyFetchResult::ok(array_values($comments)));
}

/** @return array<string, array<string, mixed>> the `data` of every delivery, by comment text */
function sentComments(): array
{
    return WebhookDelivery::query()->get()
        ->map(fn (WebhookDelivery $delivery): array => webhookBody($delivery)['data'])
        ->keyBy('text')
        ->all();
}

test('a new comment is sent with its thread, post and account', function (): void {
    $at = CarbonImmutable::parse('2026-01-02T03:04:05.678Z');
    $this->travelTo($at->addHour()->startOfSecond());
    $target = commentedTarget();
    $webhook = commentWebhook($target);

    // The nested reply arrives before its opener.
    importComments($target, fetchedComment('reply', parent: 'opener'), fetchedComment('opener', at: $at));

    $opener = PostTargetReply::query()->where('remote_reply_id', 'opener')->sole();
    $reply = PostTargetReply::query()->where('remote_reply_id', 'reply')->sole();
    $delivery = WebhookDelivery::query()->get()->sole(fn (WebhookDelivery $delivery): bool => webhookBody($delivery)['data']['id'] === $opener->id);

    expect($delivery->webhook_id)->toBe($webhook->id)
        ->and(webhookBody($delivery))->toBe([
            'type' => 'comment.received',
            'timestamp' => now()->toIso8601String(),
            'workspace_id' => $target->post->workspace_id,
            'data' => [
                'id' => $opener->id,
                'author' => ['handle' => 'fan', 'name' => 'A Fan', 'avatar_url' => 'https://img.example/fan.jpg'],
                'text' => 'text of opener',
                'created_at' => '2026-01-02T03:04:05+00:00',
                'is_ours' => false,
                'liked' => false,
                'read' => false,
                'send_status' => null,
                'send_error' => null,
                'media' => [],
                'thread_id' => $opener->id,
                'post_id' => $target->post_id,
                'post_target_id' => $target->id,
                'connected_account_id' => $target->connected_account_id,
                'platform' => 'x',
            ],
        ])
        ->and(sentComments()['text of reply'])->toMatchArray(['id' => $reply->id, 'thread_id' => $opener->id])
        ->and(WebhookDelivery::query()->count())->toBe(2);
});

test('a comment whose opener is gone is its own thread', function (): void {
    $target = commentedTarget();
    commentWebhook($target);
    $comment = PostTargetReply::factory()->for($target, 'target')->create([
        'workspace_id' => $target->post->workspace_id,
        'conversation_remote_id' => 'deleted opener',
    ]);

    CommentReceived::dispatch($comment);

    expect(webhookBody(WebhookDelivery::query()->sole())['data']['thread_id'])->toBe($comment->id);
});

test('importing the same comments again sends nothing', function (): void {
    $target = commentedTarget();
    commentWebhook($target);

    // The platform can also list one comment twice in the same fetch.
    importComments($target, fetchedComment('c1'), fetchedComment('c1'));
    importComments($target, fetchedComment('c1'), fetchedComment('c2'));

    expect(WebhookDelivery::query()->count())->toBe(2)
        ->and(array_keys(sentComments()))->toEqualCanonicalizing(['text of c1', 'text of c2']);
});

test('a comment another worker stores first is not sent by this one', function (): void {
    $target = commentedTarget();
    commentWebhook($target);
    $other = PostTargetReply::factory()->for($target, 'target')->make(['workspace_id' => $target->post->workspace_id, 'remote_reply_id' => 'c1']);
    storeAfterLookup('post_target_replies', $other);

    $inserted = importComments($target, fetchedComment('c1'));

    expect($inserted)->toBe([])
        ->and(PostTargetReply::query()->sole()->id)->toBe($other->id)
        ->and(WebhookDelivery::query()->count())->toBe(0);
});

test('our own comments are not sent', function (Platform $platform, array $account, array $target, FetchedReply $comment): void {
    $target = commentedTarget($platform, $account, $target);
    commentWebhook($target);

    importComments($target, $comment, fetchedComment('from a fan'));

    expect(array_keys(sentComments()))->toBe(['text of from a fan'])
        ->and(PostTargetReply::query()->where('remote_reply_id', $comment->remoteReplyId)->count())->toBe(1);
})->with([
    'a later part of our thread' => [Platform::X, [], ['remote_ids' => ['root', 'part-2']], fn () => fetchedComment('part-2')],
    'the account by handle' => [Platform::Threads, ['handle' => 'brand'], [], fn () => fetchedComment('mine', handle: '@Brand')],
    'the account by handle, stored with an @' => [Platform::Instagram, ['handle' => '@Brand'], [], fn () => fetchedComment('mine', handle: 'brand')],
    'the Facebook page by name' => [Platform::Facebook, ['handle' => 'brand-page', 'display_name' => 'Brand Page'], [], fn () => fetchedComment('mine', handle: 'Brand Page', name: 'Brand Page')],
]);

test('a reply we sent is not sent when the platform lists it', function (): void {
    $target = commentedTarget();
    commentWebhook($target);
    $ours = PostTargetReply::factory()->for($target, 'target')->create([
        'workspace_id' => $target->post->workspace_id,
        'remote_reply_id' => 'ours',
        'is_ours' => true,
    ]);

    importComments($target, fetchedComment('ours'));
    CommentReceived::dispatch($ours->fresh());

    expect(WebhookDelivery::query()->count())->toBe(0)
        ->and($ours->fresh()->is_ours)->toBeTrue();
});

test('an author the platform leaves out is never taken for the account', function (Platform $platform, array $account, FetchedReply $comment): void {
    $target = commentedTarget($platform, $account);
    commentWebhook($target);

    importComments($target, $comment);

    expect(array_keys(sentComments()))->toBe(["text of {$comment->remoteReplyId}"]);
})->with([
    'no handle' => [Platform::Threads, ['handle' => ''], fn () => fetchedComment('c1', handle: '', name: null)],
    'only an @' => [Platform::Threads, ['handle' => '@'], fn () => fetchedComment('c1', handle: '@')],
    'no Facebook name' => [Platform::Facebook, ['display_name' => null], fn () => fetchedComment('c1', handle: '', name: null)],
    'empty Facebook name' => [Platform::Facebook, ['display_name' => ''], fn () => fetchedComment('c1', handle: '', name: '')],
    'the same name on another platform' => [Platform::X, ['handle' => 'brand', 'display_name' => 'A Fan'], fn () => fetchedComment('c1')],
]);

test('a comment older than the webhook is not sent', function (): void {
    $target = commentedTarget();
    Webhook::factory()->create(['workspace_id' => $target->post->workspace_id, 'created_at' => now()->subHour()]);

    importComments($target,
        fetchedComment('older', at: CarbonImmutable::now()->subHours(2)),
        fetchedComment('newer', at: CarbonImmutable::now()->subMinutes(30)),
    );

    expect(array_keys(sentComments()))->toBe(['text of newer'])
        ->and(PostTargetReply::query()->count())->toBe(2);
});

test('a comment\'s media is sent without links', function (): void {
    $target = commentedTarget();
    commentWebhook($target);
    $comment = PostTargetReply::factory()->for($target, 'target')->create(['workspace_id' => $target->post->workspace_id]);
    $media = PostMedia::factory()->create(['post_target_reply_id' => $comment->id, 'alt_text' => 'A cat']);

    CommentReceived::dispatch($comment);

    expect(webhookBody(WebhookDelivery::query()->sole())['data']['media'])
        ->toBe([['id' => $media->id, 'mime' => 'image/jpeg', 'alt_text' => 'A cat']]);
});

test('comments imported inside a transaction are sent only after it commits', function (): void {
    $target = commentedTarget();
    commentWebhook($target);

    DB::transaction(function () use ($target): void {
        importComments($target, fetchedComment('kept'));
        expect(WebhookDelivery::query()->count())->toBe(0);
    });
    rescue(fn () => DB::transaction(function () use ($target): void {
        importComments($target, fetchedComment('undone'));
        throw new RuntimeException('undo');
    }), report: false);

    expect(array_keys(sentComments()))->toBe(['text of kept']);
});

test('comments stored before an import fails are sent once, with their thread', function (): void {
    $target = commentedTarget();
    commentWebhook($target);
    $comments = [fetchedComment('reply', parent: 'opener'), fetchedComment('opener'), fetchedComment('last', parent: 'opener')];
    failNthInsert(PostTargetReply::class, 3);

    expect(fn () => importComments($target, ...$comments))->toThrow(RuntimeException::class, 'insert 3 failed');

    $openerId = PostTargetReply::query()->where('remote_reply_id', 'opener')->sole()->id;
    expect(array_map(fn (array $data): string => $data['thread_id'], sentComments()))
        ->toEqualCanonicalizing(['text of reply' => $openerId, 'text of opener' => $openerId]);

    importComments($target, ...$comments);

    expect(WebhookDelivery::query()->count())->toBe(3)
        ->and(array_map(fn (array $data): string => $data['thread_id'], sentComments()))
        ->toEqualCanonicalizing(['text of reply' => $openerId, 'text of opener' => $openerId, 'text of last' => $openerId])
        ->and(PostTargetReply::query()->count())->toBe(3);
});

test('comments are sent once when notifying the author fails', function (): void {
    $target = commentedTarget();
    commentWebhook($target);
    Notification::shouldReceive('send')->once()->andThrow(new RuntimeException('notifications are down'));

    expect(fn () => importComments($target, fetchedComment('c1'), fetchedComment('c2')))
        ->toThrow(RuntimeException::class, 'notifications are down');
    importComments($target, fetchedComment('c1'), fetchedComment('c2'));

    expect(WebhookDelivery::query()->count())->toBe(2)
        ->and(array_keys(sentComments()))->toEqualCanonicalizing(['text of c1', 'text of c2']);
});

test('a second fault while sending what was stored does not hide the first', function (): void {
    Exceptions::fake();
    $target = commentedTarget();
    commentWebhook($target);
    failNthInsert(PostTargetReply::class, 2);
    DB::listen(function (QueryExecuted $query): void {
        if (str_starts_with(unquotedSql($query->sql), 'select id, post_target_id')) {
            throw new RuntimeException('threading failed');
        }
    });

    expect(fn () => importComments($target, fetchedComment('c1'), fetchedComment('c2')))
        ->toThrow(RuntimeException::class, 'insert 2 failed');

    expect(array_keys(sentComments()))->toBe(['text of c1']);
    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'threading failed');
});

test('a fault reading the stored comments again still notifies the author', function (): void {
    Exceptions::fake();
    $target = commentedTarget();
    DB::listen(function (QueryExecuted $query): void {
        if (str_starts_with(unquotedSql($query->sql), 'select * from post_target_replies where id in')) {
            throw new RuntimeException('read failed');
        }
    });

    expect(importComments($target, fetchedComment('c1')))->toHaveCount(1);

    Notification::assertSentToTimes($target->post->author, NewRepliesNotification::class, 1);
    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'read failed');
});

test('a throwing webhook layer still stores comments and notifies the author', function (): void {
    Exceptions::fake();
    $target = commentedTarget();
    commentWebhook($target);
    app()->bind(WebhookDispatcher::class, fn () => throw new RuntimeException('webhooks are broken'));

    $inserted = importComments($target, fetchedComment('c1'), fetchedComment('c2', parent: 'c1'));

    expect($inserted)->toHaveCount(2)
        ->and(PostTargetReply::query()->orderBy('remote_reply_id')->pluck('conversation_remote_id', 'remote_reply_id')->all())->toBe(['c1' => 'c1', 'c2' => 'c1'])
        ->and($target->fresh()->reply_fetched_at)->not->toBeNull()
        ->and(WebhookDelivery::query()->count())->toBe(0);
    Notification::assertSentToTimes($target->post->author, NewRepliesNotification::class, 1);
    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'webhooks are broken');
    Exceptions::assertReportedCount(2);
});

test('comments nobody subscribed to cost one webhook lookup each and one account lookup in all', function (): void {
    $target = commentedTarget();
    $tables = [];
    DB::listen(function (QueryExecuted $query) use (&$tables): void {
        if (preg_match('/^select \* from (webhooks|connected_accounts)\b/', unquotedSql($query->sql), $match) === 1) {
            $tables[] = $match[1];
        }
    });

    importComments($target, ...array_map(fetchedComment(...), ['a', 'b', 'c', 'd']));

    expect(array_count_values($tables))->toBe(['connected_accounts' => 1, 'webhooks' => 4]);
});
