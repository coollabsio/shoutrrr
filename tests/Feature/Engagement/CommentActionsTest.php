<?php

use App\Dto\Engagement\ReplyActionResult;
use App\Dto\Engagement\ReplyPostResult;
use App\Enums\EngagementStatus;
use App\Enums\Platform;
use App\Enums\ReplyStatus;
use App\Enums\SendStatus;
use App\Enums\WorkspaceRole;
use App\Jobs\SendReply;
use App\Models\ConnectedAccount;
use App\Models\ConnectedAccountSecret;
use App\Models\DirectMessage;
use App\Models\Post;
use App\Models\PostMedia;
use App\Models\PostTarget;
use App\Models\PostTargetReply;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMembership;
use App\Services\Engagement\CommentActions;
use App\Services\Engagement\CommentInbox;
use App\Services\Engagement\Contracts\EngagementConnector;
use App\Services\Engagement\EngagementConnectorRegistry;
use App\Services\Publishing\TokenManager;
use App\Support\ReplyMediaRules;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Context;
use Illuminate\Validation\ValidationException;
use Mockery\MockInterface;

beforeEach(function (): void {
    $this->workspace = Workspace::factory()->create();
    $this->user = User::factory()->create(['current_workspace_id' => $this->workspace->id]);
    WorkspaceMembership::factory()->create([
        'workspace_id' => $this->workspace->id, 'user_id' => $this->user->id, 'role' => WorkspaceRole::Owner,
    ]);
    Context::add('workspace_id', $this->workspace->id);
    $this->actingAs($this->user);

    // Platform::X so TokenManager::fresh() returns the stored token without HTTP.
    $this->account = ConnectedAccount::factory()->create([
        'workspace_id' => $this->workspace->id,
        'platform' => Platform::X,
        'token_expires_at' => now()->addHour(),
    ]);
    ConnectedAccountSecret::factory()->create([
        'connected_account_id' => $this->account->id,
        'access_token' => 'tok',
    ]);

    $this->target = PostTarget::factory()
        ->for(Post::factory()->create(['workspace_id' => $this->workspace->id]))
        ->for($this->account, 'account')
        ->create(['platform' => Platform::X, 'remote_id' => '500']);

    $this->reply = PostTargetReply::factory()->for($this->target, 'target')->create([
        'workspace_id' => $this->workspace->id,
        'platform' => Platform::X,
        'remote_reply_id' => '900',
        'parent_remote_id' => '500',
        'status' => ReplyStatus::Pending,
        'is_ours' => false,
        'read_at' => null,
    ]);
});

/**
 * @param  callable(MockInterface): void  $expectations
 */
function commentActionsBindConnector(callable $expectations): void
{
    $connector = Mockery::mock(EngagementConnector::class);
    $expectations($connector);
    $registry = Mockery::mock(EngagementConnectorRegistry::class);
    $registry->shouldReceive('for')->andReturn($connector);
    app()->instance(EngagementConnectorRegistry::class, $registry);
}

test('sync reply creates our row and marks responded', function (): void {
    commentActionsBindConnector(fn (MockInterface $c) => $c->shouldReceive('postReply')->once()->andReturn(ReplyPostResult::ok('rid-1', 'cid-1')));

    $result = app(CommentActions::class)->reply($this->reply, 'thanks!', []);

    expect($result->status)->toBe(EngagementStatus::Ok)
        ->and($result->background)->toBeFalse()
        ->and($result->possiblySent)->toBeFalse()
        ->and($result->row)->toBeInstanceOf(PostTargetReply::class)
        ->and($result->row->is_ours)->toBeTrue()
        ->and($result->row->remote_reply_id)->toBe('rid-1')
        ->and($result->row->parent_remote_id)->toBe('900');

    expect($this->reply->fresh()->status)->toBe(ReplyStatus::Responded)
        ->and($this->reply->fresh()->our_reply_remote_id)->toBe('rid-1');
});

test('connector failure on the sync path reports possiblySent', function (): void {
    commentActionsBindConnector(fn (MockInterface $c) => $c->shouldReceive('postReply')->once()->andReturn(ReplyPostResult::failed('timeout')));

    $result = app(CommentActions::class)->reply($this->reply, 'thanks!', []);

    expect($result->status)->toBe(EngagementStatus::Failed)
        ->and($result->message)->toBe('timeout')
        ->and($result->possiblySent)->toBeTrue()
        ->and($result->row)->toBeNull();
    expect($this->reply->fresh()->status)->toBe(ReplyStatus::Pending);
});

test('a rate-limited sync reply and a pre-send guard are not possiblySent', function (): void {
    commentActionsBindConnector(fn (MockInterface $c) => $c->shouldReceive('postReply')->once()->andReturn(ReplyPostResult::rateLimited('slow down')));

    $limited = app(CommentActions::class)->reply($this->reply, 'thanks!', []);

    expect($limited->status)->toBe(EngagementStatus::RateLimited)
        ->and($limited->possiblySent)->toBeFalse();

    $orphan = $this->reply->fresh();
    $orphan->target->setRelation('account', null);
    $missing = app(CommentActions::class)->reply($orphan, 'thanks!', []);

    expect($missing->status)->toBe(EngagementStatus::Unsupported)
        ->and($missing->message)->toBe('This account is no longer connected.')
        ->and($missing->possiblySent)->toBeFalse();
});

test('disabled account blocks reply but not like', function (): void {
    $this->account->forceFill(['disabled_at' => now()])->save();

    commentActionsBindConnector(function (MockInterface $c): void {
        $c->shouldNotReceive('postReply');
        $c->shouldReceive('likeReply')->once()->andReturn(ReplyActionResult::ok('like-1'));
    });

    $actions = app(CommentActions::class);
    $reply = $actions->reply($this->reply, 'thanks!', []);

    expect($reply->status)->toBe(EngagementStatus::Unsupported)
        ->and($reply->message)->toBe('This account is disabled in the workspace. Enable it to reply.')
        ->and($reply->possiblySent)->toBeFalse();

    $like = $actions->like($this->reply->fresh());

    expect($like->status)->toBe(EngagementStatus::Ok);
    expect($this->reply->fresh()->liked_at)->not->toBeNull()
        ->and($this->reply->fresh()->like_remote_id)->toBe('like-1');
});

test('media reply goes to background and links media to our row', function (): void {
    Bus::fake();
    $media = PostMedia::factory()->create(['workspace_id' => $this->workspace->id]);

    commentActionsBindConnector(fn (MockInterface $c) => $c->shouldNotReceive('postReply'));

    $result = app(CommentActions::class)->reply($this->reply, 'with pic', [$media->id]);

    expect($result->status)->toBe(EngagementStatus::Ok)
        ->and($result->background)->toBeTrue()
        ->and($result->possiblySent)->toBeFalse()
        ->and($result->row->send_status)->toBe(SendStatus::Sending);

    $ourRowId = $result->row->id;
    Bus::assertDispatched(SendReply::class, fn (SendReply $job): bool => $job->ourRowId === $ourRowId
        && $job->parentReplyId === $this->reply->id
        && $job->mediaIds === [$media->id]);

    commentActionsBindConnector(fn (MockInterface $c) => $c->shouldReceive('postReply')->once()->andReturn(ReplyPostResult::ok('rid-media', 'cid')));

    (new SendReply($ourRowId, $this->reply->id, [$media->id], 'with pic', Platform::X))
        ->handle(app(EngagementConnectorRegistry::class), app(TokenManager::class));

    expect($media->fresh()->post_target_reply_id)->toBe($ourRowId)
        ->and($media->fresh()->reply->is($result->row))->toBeTrue();
});

test('a failed background send leaves the media unclaimed so the retry can reuse it', function (): void {
    $media = PostMedia::factory()->create(['workspace_id' => $this->workspace->id]);
    $ourRow = PostTargetReply::factory()->for($this->target, 'target')->create([
        'workspace_id' => $this->workspace->id, 'platform' => Platform::X, 'is_ours' => true,
        'send_status' => SendStatus::Sending->value, 'parent_remote_id' => '900',
    ]);

    commentActionsBindConnector(fn (MockInterface $c) => $c->shouldReceive('postReply')->once()->andReturn(ReplyPostResult::failed('nope')));

    (new SendReply($ourRow->id, $this->reply->id, [$media->id], 'with pic', Platform::X))
        ->handle(app(EngagementConnectorRegistry::class), app(TokenManager::class));

    expect($ourRow->fresh()->send_status)->toBe(SendStatus::Failed)
        ->and($media->fresh()->post_target_reply_id)->toBeNull();
});

test('reply refuses media that belongs to a post', function (): void {
    Bus::fake();
    $postMedia = PostMedia::factory()->create([
        'workspace_id' => $this->workspace->id,
        'post_id' => Post::factory()->create(['workspace_id' => $this->workspace->id])->id,
    ]);

    commentActionsBindConnector(fn (MockInterface $c) => $c->shouldNotReceive('postReply'));

    $this->postJson(route('engagement.respond', $this->reply), ['text' => 'hi', 'media' => [$postMedia->id]])
        ->assertStatus(422)
        ->assertJsonValidationErrors('media.0');

    expect(fn () => app(CommentActions::class)->reply($this->reply, 'hi', [$postMedia->id]))
        ->toThrow(ValidationException::class);

    Bus::assertNotDispatched(SendReply::class);
    expect(PostTargetReply::withoutGlobalScopes()->where('is_ours', true)->exists())->toBeFalse();
});

test('reply media rules reject unknown, foreign, attached and unsupported media', function (): void {
    $fresh = PostMedia::factory()->create(['workspace_id' => $this->workspace->id]);
    $foreign = PostMedia::factory()->create(['workspace_id' => Workspace::factory()->create()->id]);
    $onReply = PostMedia::factory()->create(['workspace_id' => $this->workspace->id, 'post_target_reply_id' => $this->reply->id]);
    $onMessage = PostMedia::factory()->create([
        'workspace_id' => $this->workspace->id,
        'direct_message_id' => DirectMessage::factory()->create(['workspace_id' => $this->workspace->id])->id,
    ]);

    $resolve = fn (Platform $platform, array $ids, string $kind = 'reply') => ReplyMediaRules::resolve($this->workspace->id, $platform, $ids, $kind);

    expect($resolve(Platform::X, [$fresh->id])->pluck('id')->all())->toBe([$fresh->id])
        ->and($resolve(Platform::X, [])->all())->toBe([]);

    $queries = queriesBinding('unknown');

    foreach ([['unknown'], [$foreign->id], [$onReply->id], [$onMessage->id]] as $ids) {
        expect(fn () => $resolve(Platform::X, $ids))->toThrow(ValidationException::class);
    }

    expect($queries->getArrayCopy())->toBe([]);

    expect(fn () => $resolve(Platform::LinkedIn, [$fresh->id]))->toThrow(ValidationException::class, 'LinkedIn')
        ->and(fn () => $resolve(Platform::Bluesky, [$fresh->id], 'dm'))->toThrow(ValidationException::class, 'Bluesky')
        ->and($resolve(Platform::X, [$fresh->id], 'dm')->pluck('id')->all())->toBe([$fresh->id]);

    $tooMany = PostMedia::factory()->count(5)->create(['workspace_id' => $this->workspace->id])->pluck('id')->all();
    expect(fn () => $resolve(Platform::X, $tooMany))->toThrow(ValidationException::class);
});

test('thread read is pure', function (): void {
    $later = PostTargetReply::factory()->for($this->target, 'target')->create([
        'workspace_id' => $this->workspace->id,
        'platform' => Platform::X,
        'remote_reply_id' => '901',
        'parent_remote_id' => '900',
        'remote_created_at' => $this->reply->remote_created_at->addMinute(),
        'is_ours' => false,
        'read_at' => null,
    ]);

    $thread = app(CommentInbox::class)->thread($later);

    expect($thread->pluck('id')->all())->toBe([$this->reply->id, $later->id]);
    expect($this->reply->fresh()->read_at)->toBeNull()
        ->and($later->fresh()->read_at)->toBeNull();

    $this->getJson(route('engagement.thread', $later))->assertOk();

    expect($this->reply->fresh()->read_at)->not->toBeNull()
        ->and($later->fresh()->read_at)->not->toBeNull();
});

test('inbox status filter maps the api spelling onto the web filter', function (): void {
    $read = PostTargetReply::factory()->for($this->target, 'target')->create([
        'workspace_id' => $this->workspace->id, 'platform' => Platform::X, 'remote_reply_id' => 'r-read', 'read_at' => now(),
    ]);
    $archived = PostTargetReply::factory()->for($this->target, 'target')->create([
        'workspace_id' => $this->workspace->id, 'platform' => Platform::X, 'remote_reply_id' => 'r-arch', 'status' => ReplyStatus::Archived,
    ]);

    $ids = fn (array $filters): array => app(CommentInbox::class)->filter($filters)(PostTargetReply::query())
        ->pluck('id')->sort()->values()->all();
    $sorted = fn (array $values): array => collect($values)->sort()->values()->all();

    expect($ids([]))->toBe($sorted([$this->reply->id, $read->id]))
        ->and($ids(['status' => 'unread']))->toBe([$this->reply->id])
        ->and($ids(['status' => 'read']))->toBe([$read->id])
        ->and($ids(['status' => 'archived']))->toBe([$archived->id])
        ->and($ids(['status' => 'all']))->toBe($sorted([$this->reply->id, $read->id, $archived->id]))
        ->and($ids(['unread' => true]))->toBe([$this->reply->id]);
});

test('find is scoped to the current workspace and tolerates malformed ids', function (): void {
    $inbox = app(CommentInbox::class);
    $foreign = PostTargetReply::factory()->create(['workspace_id' => Workspace::factory()->create()->id]);

    expect($inbox->find($this->reply->id)?->is($this->reply))->toBeTrue()
        ->and($inbox->find($foreign->id))->toBeNull()
        ->and($inbox->find('not-a-uuid'))->toBeNull();
});

test('threads groups the inbox like the web list', function (): void {
    PostTargetReply::factory()->for($this->target, 'target')->create([
        'workspace_id' => $this->workspace->id, 'platform' => Platform::X, 'remote_reply_id' => '901',
        'parent_remote_id' => '900', 'conversation_remote_id' => '900',
        'remote_created_at' => $this->reply->remote_created_at->addMinute(),
    ]);
    $this->reply->forceFill(['conversation_remote_id' => '900'])->save();

    $page = app(CommentInbox::class)->threads([], 1, 25);

    expect($page->total())->toBe(1)
        ->and($page->items()[0]['reply_count'])->toBe(2)
        ->and($page->items()[0]['unread_count'])->toBe(2)
        ->and($page->items()[0]['reply']->remote_reply_id)->toBe('901');
});
