<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\WebhookDeliveryStatus;
use App\Enums\WebhookEvent;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<WebhookDelivery>
 */
class WebhookDeliveryFactory extends Factory
{
    protected $model = WebhookDelivery::class;

    public function definition(): array
    {
        return [
            'webhook_id' => Webhook::factory(),
            'workspace_id' => fn (array $attributes) => Webhook::query()->withoutGlobalScopes()->whereKey($attributes['webhook_id'])->value('workspace_id'),
            'run_id' => (string) Str::uuid(),
            'event' => WebhookEvent::PostPublished,
            'body' => '{"type":"post.published","data":{}}',
            'status' => WebhookDeliveryStatus::Pending,
            'attempts' => 0,
        ];
    }

    public function delivered(): static
    {
        return $this->state(fn (): array => [
            'status' => WebhookDeliveryStatus::Delivered,
            'attempts' => 1,
            'response_code' => 200,
            'delivered_at' => now(),
        ]);
    }

    public function failed(): static
    {
        return $this->state(fn (): array => [
            'status' => WebhookDeliveryStatus::Failed,
            'attempts' => 8,
            'response_code' => 500,
            'error' => 'Returned HTTP 500.',
        ]);
    }
}
