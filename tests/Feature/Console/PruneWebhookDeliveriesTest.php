<?php

declare(strict_types=1);

use App\Enums\WebhookDeliveryStatus;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Services\Webhooks\WebhookManager;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

test('prunes finished deliveries past 30 days', function (): void {
    $webhook = Webhook::factory()->create();
    $aged = fn (int $days): array => ['webhook_id' => $webhook->id, 'created_at' => now()->subDays($days), 'updated_at' => now()->subDays($days)];

    $oldDelivered = WebhookDelivery::factory()->delivered()->create($aged(31));
    $oldFailed = WebhookDelivery::factory()->failed()->create($aged(31));
    $recentDelivered = WebhookDelivery::factory()->delivered()->create($aged(29));
    $recentFailed = WebhookDelivery::factory()->failed()->create($aged(29));

    $this->artisan('shoutrrr:prune-webhook-deliveries')
        ->expectsOutputToContain('Pruned 2 webhook deliveries. Marked 0 as lost by the queue.')
        ->assertSuccessful();

    expect(WebhookDelivery::query()->whereKey([$oldDelivered->id, $oldFailed->id])->exists())->toBeFalse()
        ->and(WebhookDelivery::query()->whereKey([$recentDelivered->id, $recentFailed->id])->count())->toBe(2);
});

test('a large log is pruned in chunks', function (): void {
    $webhook = Webhook::factory()->create();
    $rows = array_map(static fn (): array => [
        'id' => (string) Str::uuid(),
        'webhook_id' => $webhook->id,
        'workspace_id' => $webhook->workspace_id,
        'run_id' => (string) Str::uuid(),
        'event' => 'post.published',
        'body' => '{}',
        'status' => 'delivered',
        'created_at' => now()->subDays(31),
        'updated_at' => now()->subDays(31),
    ], range(1, 1201));

    foreach (array_chunk($rows, 100) as $chunk) {
        DB::table('webhook_deliveries')->insert($chunk);
    }

    $deletes = [];
    DB::listen(function (QueryExecuted $query) use (&$deletes): void {
        if (str_starts_with($query->sql, 'delete')) {
            $deletes[] = $query;
        }
    });

    $this->artisan('shoutrrr:prune-webhook-deliveries')
        ->expectsOutputToContain('Pruned 1201 webhook deliveries')
        ->assertSuccessful();

    expect(WebhookDelivery::query()->count())->toBe(0)
        ->and(count($deletes))->toBe(3);
});

test('rescues deliveries whose job was lost', function (): void {
    Queue::fake();
    $webhook = Webhook::factory()->create();
    $pending = fn (array $state): WebhookDelivery => WebhookDelivery::factory()->create(['webhook_id' => $webhook->id, ...$state]);

    $lost = $pending(['created_at' => now()->subDays(8), 'updated_at' => now()->subDays(8), 'next_attempt_at' => now()->subDays(7)]);
    $recent = $pending(['created_at' => now()->subDays(6), 'updated_at' => now()->subDays(6)]);
    // Its job expired this minute, but a run that started just before may still be sending.
    $expiring = $pending(['created_at' => now()->subDays(7), 'updated_at' => now()->subDays(7)->subMinute()]);
    // Resent six days ago: that job may still be queued, however old the row is.
    $resent = $pending(['created_at' => now()->subDays(40), 'updated_at' => now()->subDays(6)]);

    $this->artisan('shoutrrr:prune-webhook-deliveries')
        ->expectsOutputToContain('Pruned 0 webhook deliveries. Marked 1 as lost by the queue.')
        ->assertSuccessful();

    expect($lost->refresh()->status)->toBe(WebhookDeliveryStatus::Failed)
        ->and($lost->error)->toBe('The queue lost this delivery.')
        ->and($lost->next_attempt_at)->toBeNull()
        ->and($recent->refresh()->status)->toBe(WebhookDeliveryStatus::Pending)
        ->and($recent->error)->toBeNull()
        ->and($expiring->refresh()->status)->toBe(WebhookDeliveryStatus::Pending)
        ->and($resent->refresh()->status)->toBe(WebhookDeliveryStatus::Pending);

    Context::add('workspace_id', $webhook->workspace_id);
    expect(app(WebhookManager::class)->resend($lost)->status)->toBe(WebhookDeliveryStatus::Pending);
});

test('an old delivery that was resent and lost can still be resent before it is pruned', function (): void {
    $lost = WebhookDelivery::factory()->create(['created_at' => now()->subDays(45), 'updated_at' => now()->subDays(8)]);

    $this->artisan('shoutrrr:prune-webhook-deliveries')->assertSuccessful();

    expect($lost->refresh()->status)->toBe(WebhookDeliveryStatus::Failed);
});

test('a delivery resent while the command runs is left alone', function (string $status, int $days): void {
    $delivery = WebhookDelivery::factory()->create([
        'status' => $status,
        'created_at' => now()->subDays($days),
        'updated_at' => now()->subDays($days),
    ]);
    $runId = (string) Str::uuid();
    $resent = false;

    // Someone resends it right after the command has picked it.
    DB::listen(function (QueryExecuted $query) use ($delivery, $status, $runId, &$resent): void {
        if (! $resent && str_starts_with($query->sql, 'select') && in_array($status, $query->bindings, true)) {
            $resent = true;
            DB::table('webhook_deliveries')->where('id', $delivery->id)->update(['status' => 'pending', 'run_id' => $runId, 'updated_at' => now()]);
        }
    });

    $this->artisan('shoutrrr:prune-webhook-deliveries')->assertSuccessful();

    expect($resent)->toBeTrue()
        ->and($delivery->refresh()->status)->toBe(WebhookDeliveryStatus::Pending)
        ->and($delivery->run_id)->toBe($runId)
        ->and($delivery->error)->toBeNull();
})->with([
    'a finished one about to be deleted' => ['failed', 31],
    'a lost one about to be marked failed' => ['pending', 8],
]);

test('the prune is scheduled daily', function (): void {
    $this->artisan('schedule:list')->assertSuccessful();

    $event = collect(app(Schedule::class)->events())
        ->first(fn (Event $event): bool => str_contains((string) $event->command, 'shoutrrr:prune-webhook-deliveries'));

    expect($event?->expression)->toBe('30 2 * * *');
});
