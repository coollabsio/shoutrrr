<?php

use App\Enums\PostStatus;
use App\Mcp\Servers\ShoutrrrServer;
use App\Mcp\Tools\SchedulePostTool;
use App\Models\ApiKey;
use App\Models\Conversation;
use App\Models\DirectMessage;
use App\Models\Post;
use App\Models\PostShare;
use App\Models\PostTargetReply;
use App\Models\User;
use App\Models\Workspace;

test('schedule_post sets a future scheduled time', function (): void {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $user->forceFill(['current_workspace_id' => $workspace->id])->save();
    bindTokenToWorkspace($user, $workspace);

    $post = Post::factory()->for($workspace)->create(['status' => PostStatus::Draft->value]);
    $when = now()->addDay()->toIso8601String();

    $response = ShoutrrrServer::actingAs($user)->tool(SchedulePostTool::class, [
        'post_id' => $post->id, 'scheduled_at' => $when,
    ]);

    $response->assertOk();
    expect($post->fresh()->status)->toBe(PostStatus::Scheduled);
});

test('schedule_post rejects a past time', function (): void {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $user->forceFill(['current_workspace_id' => $workspace->id])->save();
    bindTokenToWorkspace($user, $workspace);
    $post = Post::factory()->for($workspace)->create();

    $response = ShoutrrrServer::actingAs($user)->tool(SchedulePostTool::class, [
        'post_id' => $post->id, 'scheduled_at' => now()->subDay()->toIso8601String(),
    ]);
    $response->assertHasErrors();
});

test('schedule_post stores a time with an offset as the matching UTC instant', function (): void {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $user->forceFill(['current_workspace_id' => $workspace->id])->save();
    bindTokenToWorkspace($user, $workspace);
    $post = Post::factory()->for($workspace)->create(['status' => PostStatus::Draft->value]);
    $when = now('+11:00')->addDays(2)->startOfSecond();

    ShoutrrrServer::actingAs($user)->tool(SchedulePostTool::class, [
        'post_id' => $post->id, 'scheduled_at' => $when->toIso8601String(),
    ])->assertOk();

    expect($post->fresh()->scheduled_at->getTimestamp())->toBe($when->getTimestamp());
});

test('models holding outside times convert offsets to UTC', function (string $model, string $column): void {
    $record = new $model;
    $record->{$column} = '2030-01-15T09:00:00+11:00';

    expect($record->getAttributes()[$column])->toBe('2030-01-14 22:00:00');
})->with([
    [Post::class, 'scheduled_at'],
    [PostShare::class, 'expires_at'],
    [ApiKey::class, 'expires_at'],
    [PostTargetReply::class, 'remote_created_at'],
    [DirectMessage::class, 'remote_created_at'],
    [Conversation::class, 'messaging_window_expires_at'],
]);
