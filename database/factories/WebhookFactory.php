<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\WebhookDisabledReason;
use App\Enums\WebhookEvent;
use App\Models\User;
use App\Models\Webhook;
use App\Models\Workspace;
use App\Services\Webhooks\WebhookSigner;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Webhook>
 */
class WebhookFactory extends Factory
{
    protected $model = Webhook::class;

    public function definition(): array
    {
        return [
            'workspace_id' => Workspace::factory(),
            'created_by_user_id' => User::factory(),
            'name' => $this->faker->words(2, true),
            'url' => 'https://hooks.example.com/in',
            'events' => array_map(static fn (WebhookEvent $event): string => $event->value, WebhookEvent::subscribable()),
            'secret' => WebhookSigner::newSecret(),
        ];
    }

    public function off(): static
    {
        return $this->state(fn (): array => [
            'disabled_at' => now(),
            'disabled_reason' => WebhookDisabledReason::Manual,
        ]);
    }

    public function failingSince(CarbonInterface $since): static
    {
        return $this->state(fn (): array => ['first_failed_at' => $since]);
    }
}
