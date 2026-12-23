<?php

declare(strict_types=1);

use App\Enums\PostStatus;
use App\Enums\PostTargetStatus;
use App\Jobs\PublishPostTarget;
use App\Models\Post;
use Illuminate\Support\Facades\Queue;

test('the web refuses to retry a target through a post it does not belong to', function (): void {
    Queue::fake();
    [$user, $workspace] = ownerActingIn();
    $post = Post::factory()->for($workspace)->create(['author_id' => $user->id, 'status' => PostStatus::Partial]);
    $other = Post::factory()->for($workspace)->create(['author_id' => $user->id, 'status' => PostStatus::Failed]);
    $target = addPublishableTarget($other);
    $target->update(['status' => PostTargetStatus::Failed]);

    $this->postJson("/posts/{$post->id}/targets/{$target->id}/retry")->assertNotFound();

    expect($target->fresh()->status)->toBe(PostTargetStatus::Failed);
    Queue::assertNotPushed(PublishPostTarget::class);
});
