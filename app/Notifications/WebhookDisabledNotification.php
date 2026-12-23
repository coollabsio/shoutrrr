<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Enums\NotificationType;
use App\Enums\WebhookDisabledReason;
use App\Notifications\Concerns\GatedByPreferences;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class WebhookDisabledNotification extends Notification implements ShouldQueue
{
    use GatedByPreferences;
    use Queueable;

    public function __construct(
        private string $workspaceId,
        private string $webhookName,
        private WebhookDisabledReason $reason,
    ) {
        $this->afterCommit();
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return $this->gatedVia($notifiable, NotificationType::WebhookDisabled);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return $this->databasePayload($this->workspaceId, [
            'event' => NotificationType::WebhookDisabled->value,
            'title' => 'Webhook turned off',
            'body' => $this->body(),
            'href' => $this->href(),
            'icon' => 'webhook',
        ]);
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Webhook turned off')
            ->line($this->body())
            ->action('View webhooks', $this->href());
    }

    private function body(): string
    {
        return $this->reason === WebhookDisabledReason::Gone
            ? "\"{$this->webhookName}\" was turned off because the receiver said it no longer wants events."
            : "\"{$this->webhookName}\" was turned off after failing for 5 days.";
    }

    private function href(): string
    {
        return route('settings.workspace.webhooks');
    }
}
