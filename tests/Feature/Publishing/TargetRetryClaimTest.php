<?php

declare(strict_types=1);

use App\Enums\PostStatus;
use App\Enums\PostTargetStatus;
use App\Jobs\PublishPostTarget;
use App\Mcp\Servers\ShoutrrrServer;
use App\Mcp\Tools\RetryPostTargetTool;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Publishing\TargetRetrier;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

beforeEach(fn () => Queue::fake());

/** A failed post with one failed target that a retry may send again. */
function failedTargetToRetry(Workspace $workspace): PostTarget
{
    $post = Post::factory()->for($workspace)->create(['status' => PostStatus::Failed]);
    $target = addPublishableTarget($post);
    $target->update(['status' => PostTargetStatus::Failed, 'error_message' => 'rejected', 'attempts' => 1]);

    return $target->fresh();
}

/**
 * Act as a second retry: claim $target the moment TargetRetrier starts, after the
 * code under test has already seen it as failed.
 */
function retryTargetMeanwhile(PostTarget $target): void
{
    $done = false;
    DB::listen(function (QueryExecuted $query) use ($target, &$done): void {
        if (! $done && str_contains(unquotedSql($query->sql), 'from post_targets where post_id = ? and post_targets.id != ?')) {
            $done = true;
            PostTarget::query()->whereKey($target->id)->toBase()->update(['status' => PostTargetStatus::Pending->value, 'error_message' => null]);
        }
    });
}

test('a second retry of a target already retried queues nothing', function (): void {
    $target = failedTargetToRetry(Workspace::factory()->create());
    $stale = $target->fresh();
    $retrier = app(TargetRetrier::class);

    expect($retrier->retry($target->post, $target))->toBeTrue()
        ->and($retrier->retry($stale->post, $stale))->toBeFalse();

    Queue::assertPushed(PublishPostTarget::class, 1);
    expect($target->fresh()->status)->toBe(PostTargetStatus::Pending);
});

test('a retry that loses the target to another retry is refused like a target that is not retryable', function (Closure $entryPoint): void {
    [$workspace, $retry] = $entryPoint();
    $target = failedTargetToRetry($workspace);
    retryTargetMeanwhile($target);

    $retry($target);

    Queue::assertNotPushed(PublishPostTarget::class);
    expect($target->fresh()->status)->toBe(PostTargetStatus::Pending);
})->with([
    'web' => [function (): array {
        [, $workspace] = ownerActingIn();

        return [$workspace, fn (PostTarget $target) => test()
            ->postJson("/posts/{$target->post_id}/targets/{$target->id}/retry")
            ->assertStatus(409)];
    }],
    'REST' => [function (): array {
        [, $workspace, $token] = issuedKey();

        return [$workspace, fn (PostTarget $target) => test()->withToken($token)
            ->postJson("/api/v1/posts/{$target->post_id}/targets/{$target->id}/retry")
            ->assertStatus(422)
            ->assertJsonPath('message', 'Only failed or skipped targets can be retried.')];
    }],
    'MCP' => [function (): array {
        $user = User::factory()->create();
        $workspace = Workspace::factory()->create();
        $user->forceFill(['current_workspace_id' => $workspace->id])->save();
        bindTokenToWorkspace($user, $workspace);

        return [$workspace, fn (PostTarget $target) => ShoutrrrServer::actingAs($user)->tool(RetryPostTargetTool::class, [
            'post_id' => $target->post_id,
            'target_id' => $target->id,
            'confirm' => true,
        ])->assertHasErrors(['Only failed or skipped targets can be retried.'])];
    }],
]);
