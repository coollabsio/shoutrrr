<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\User;
use App\Models\Webhook;
use Illuminate\Support\Facades\Context;

/**
 * Reading needs the same permission as changing: URLs often contain secrets and
 * the delivery log contains direct messages.
 */
class WebhookPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->canManage($user);
    }

    public function view(User $user, Webhook $webhook): bool
    {
        return $this->ownsWebhook($webhook) && $this->canManage($user);
    }

    public function create(User $user): bool
    {
        return $this->canManage($user);
    }

    public function update(User $user, Webhook $webhook): bool
    {
        return $this->ownsWebhook($webhook) && $this->canManage($user);
    }

    public function delete(User $user, Webhook $webhook): bool
    {
        return $this->ownsWebhook($webhook) && $this->canManage($user);
    }

    private function canManage(User $user): bool
    {
        return $user->hasAllPermissions(['workspace.settings.manage'], Context::get('workspace_id'));
    }

    private function ownsWebhook(Webhook $webhook): bool
    {
        return $webhook->workspace_id === Context::get('workspace_id');
    }
}
