<?php

declare(strict_types=1);

use App\Enums\Platform;
use App\Mcp\Servers\ShoutrrrServer;
use App\Mcp\Tools\AddPostVideoFromUrlTool;
use App\Mcp\Tools\CheckPostTool;
use App\Mcp\Tools\CreateAccountSetTool;
use App\Mcp\Tools\CreatePostTool;
use App\Mcp\Tools\CreateShareLinkTool;
use App\Mcp\Tools\DeleteAccountSetTool;
use App\Mcp\Tools\DeletePostTool;
use App\Mcp\Tools\DeleteShareTool;
use App\Mcp\Tools\GetAccountAnalyticsTool;
use App\Mcp\Tools\GetBestPostingTimesTool;
use App\Mcp\Tools\GetPostMetricsTool;
use App\Mcp\Tools\GetPostTool;
use App\Mcp\Tools\ListPostAnalyticsTool;
use App\Mcp\Tools\ListPostsTool;
use App\Mcp\Tools\ListSharesTool;
use App\Mcp\Tools\PublishPostTool;
use App\Mcp\Tools\QueuePostTool;
use App\Mcp\Tools\RemovePostMediaTool;
use App\Mcp\Tools\ReplyToCommentTool;
use App\Mcp\Tools\RetryPostTargetTool;
use App\Mcp\Tools\SchedulePostTool;
use App\Mcp\Tools\SendDirectMessageTool;
use App\Mcp\Tools\UpdateAccountSetTool;
use App\Mcp\Tools\UpdatePostTool;
use App\Models\AccountSet;
use App\Models\ConnectedAccount;
use App\Models\Conversation;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\PostTargetReply;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Pagination\Cursor;

/*
 * The MCP side of tests/Feature/Api/MalformedIdsTest.php: the tool answers with
 * an error, and no query binds the malformed id.
 */

/**
 * @return array{0: User, 1: Workspace, 2: Post}
 */
function malformedIdsActor(): array
{
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $user->forceFill(['current_workspace_id' => $workspace->id])->save();
    bindTokenToWorkspace($user, $workspace);

    return [$user, $workspace, Post::factory()->create(['workspace_id' => $workspace->id])];
}

test('a tool answers a malformed id with an error', function (string $tool, array $arguments, string $error): void {
    [$user, $workspace, $post] = malformedIdsActor();
    $set = AccountSet::factory()->create(['workspace_id' => $workspace->id]);
    array_walk_recursive($arguments, function (mixed &$value) use ($post, $set): void {
        $value = match ($value) {
            '{post}' => $post->id,
            '{set}' => $set->id,
            default => $value,
        };
    });
    $queries = queriesBinding('not-a-uuid');

    ShoutrrrServer::actingAs($user)->tool($tool, $arguments)->assertHasErrors([$error]);

    expect($queries->getArrayCopy())->toBe([])
        ->and(Post::query()->count())->toBe(1)
        ->and(AccountSet::query()->count())->toBe(1);
})->with(function (): array {
    $noPost = 'No post with that id exists in this workspace.';
    $noSet = 'No account set with that id exists in this workspace.';
    $content = ['base_text' => 'x', 'destination' => ['kind' => 'all']];

    return [
        'get_post' => [GetPostTool::class, ['post_id' => 'not-a-uuid'], $noPost],
        'check_post' => [CheckPostTool::class, ['post_id' => 'not-a-uuid'], $noPost],
        'get_post_metrics' => [GetPostMetricsTool::class, ['post_id' => 'not-a-uuid'], $noPost],
        'update_post' => [UpdatePostTool::class, ['post_id' => 'not-a-uuid', ...$content], $noPost],
        'delete_post' => [DeletePostTool::class, ['post_id' => 'not-a-uuid', 'confirm' => true], $noPost],
        'schedule_post' => [SchedulePostTool::class, ['post_id' => 'not-a-uuid', 'scheduled_at' => '2099-01-01T00:00:00Z'], $noPost],
        'queue_post' => [QueuePostTool::class, ['post_id' => 'not-a-uuid'], $noPost],
        'publish_post' => [PublishPostTool::class, ['post_id' => 'not-a-uuid', 'confirm' => true], $noPost],
        'retry_post_target, post' => [RetryPostTargetTool::class, ['post_id' => 'not-a-uuid', 'target_id' => 'not-a-uuid', 'confirm' => true], $noPost],
        'retry_post_target, target' => [RetryPostTargetTool::class, ['post_id' => '{post}', 'target_id' => 'not-a-uuid', 'confirm' => true], 'No such target on that post.'],
        'create_share_link' => [CreateShareLinkTool::class, ['post_id' => 'not-a-uuid'], $noPost],
        'list_shares' => [ListSharesTool::class, ['post_id' => 'not-a-uuid'], $noPost],
        'delete_share, post' => [DeleteShareTool::class, ['post_id' => 'not-a-uuid', 'share_id' => 'not-a-uuid'], $noPost],
        'delete_share, share' => [DeleteShareTool::class, ['post_id' => '{post}', 'share_id' => 'not-a-uuid'], 'No share with that id exists for this post.'],
        'add_post_video_from_url' => [AddPostVideoFromUrlTool::class, ['url' => 'https://example.com/a.mp4', 'post_id' => 'not-a-uuid'], $noPost],
        'remove_post_media' => [RemovePostMediaTool::class, ['media_id' => 'not-a-uuid'], 'No media with that id exists in this workspace.'],
        'update_account_set' => [UpdateAccountSetTool::class, ['account_set_id' => 'not-a-uuid', 'name' => 'x'], $noSet],
        'update_account_set, member' => [UpdateAccountSetTool::class, ['account_set_id' => '{set}', 'name' => 'x', 'connected_account_ids' => ['not-a-uuid']], 'connected_account_ids.0 field must be a valid UUID.'],
        'delete_account_set' => [DeleteAccountSetTool::class, ['account_set_id' => 'not-a-uuid'], $noSet],
        'create_account_set, member' => [CreateAccountSetTool::class, ['name' => 'x', 'connected_account_ids' => ['not-a-uuid']], 'connected_account_ids.0 field must be a valid UUID.'],
        'create_post, media' => [CreatePostTool::class, [...$content, 'media_ids' => ['not-a-uuid']], 'media_ids.0 field must be a valid UUID.'],
        'create_post, empty media id' => [CreatePostTool::class, [...$content, 'media_ids' => ['']], 'media_ids.0 field is required.'],
        'update_post, destination' => [UpdatePostTool::class, ['post_id' => '{post}', 'base_text' => 'x', 'destination' => ['kind' => 'account', 'id' => 'not-a-uuid']], 'destination.id field must be a valid UUID.'],
        'get_account_analytics' => [GetAccountAnalyticsTool::class, ['account_id' => 'not-a-uuid'], 'account id field must be a valid UUID.'],
        'list_post_analytics' => [ListPostAnalyticsTool::class, ['account_id' => 'not-a-uuid'], 'account id field must be a valid UUID.'],
        'get_best_posting_times' => [GetBestPostingTimesTool::class, ['account_id' => 'not-a-uuid'], 'account id field must be a valid UUID.'],
        'list_posts, cursor' => [ListPostsTool::class, ['cursor' => (new Cursor(['id' => 'not-a-uuid']))->encode()], 'This cursor was not issued by this list.'],
    ];
});

test('reply_to_comment and send_direct_message answer a malformed media id with an error', function (): void {
    [$user, $workspace, $post] = malformedIdsActor();
    $account = ConnectedAccount::factory()->create(['workspace_id' => $workspace->id, 'platform' => Platform::X]);
    $target = PostTarget::factory()->for($post)->for($account, 'account')->create(['platform' => Platform::X]);
    $comment = PostTargetReply::factory()->for($target, 'target')->create(['workspace_id' => $workspace->id, 'platform' => Platform::X]);
    $conversation = Conversation::factory()->create(['workspace_id' => $workspace->id, 'connected_account_id' => $account->id, 'platform' => Platform::X]);
    $queries = queriesBinding('not-a-uuid');
    $arguments = ['text' => 'hi', 'media_ids' => ['not-a-uuid'], 'confirm' => true];

    ShoutrrrServer::actingAs($user)->tool(ReplyToCommentTool::class, ['comment_id' => $comment->id, ...$arguments])
        ->assertHasErrors(['The media_ids.0 field must be a valid UUID.']);
    ShoutrrrServer::actingAs($user)->tool(SendDirectMessageTool::class, ['conversation_id' => $conversation->id, ...$arguments])
        ->assertHasErrors(['The media_ids.0 field must be a valid UUID.']);

    expect($queries->getArrayCopy())->toBe([]);
});
