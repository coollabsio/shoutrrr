<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\ConnectedAccount;

/**
 * One connected account as the REST API, MCP and webhooks show it.
 */
final class ConnectedAccountView
{
    /**
     * `enabled` is false when the account is turned off in the workspace: posts skip it.
     *
     * @return array{id: string, platform: string, platform_label: string, handle: string, display_name: ?string, status: string, status_label: string, enabled: bool, token_expires_at: ?string, limits: array<string, mixed>}
     */
    public static function make(ConnectedAccount $account): array
    {
        return [
            'id' => $account->id,
            'platform' => $account->platform->value,
            'platform_label' => $account->platform->label(),
            'handle' => $account->handle,
            'display_name' => $account->display_name,
            'status' => $account->status->value,
            'status_label' => $account->status->label(),
            'enabled' => ! $account->isDisabled(),
            'token_expires_at' => $account->token_expires_at?->toIso8601String(),
            'limits' => AccountLimits::for($account),
        ];
    }
}
