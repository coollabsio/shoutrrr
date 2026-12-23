<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;

/** @return array<string, bool> whether each table and column the migration adds is there */
function agentApiSchema(): array
{
    return [
        'api_idempotency_keys' => Schema::hasTable('api_idempotency_keys'),
        'webhooks' => Schema::hasTable('webhooks'),
        'webhook_deliveries' => Schema::hasTable('webhook_deliveries'),
        'mcp_grant_workspaces.access' => Schema::hasColumn('mcp_grant_workspaces', 'access'),
        'mcp_grant_workspaces.last_used_at' => Schema::hasColumn('mcp_grant_workspaces', 'last_used_at'),
        'post_media.post_target_reply_id' => Schema::hasColumn('post_media', 'post_target_reply_id'),
        'connected_accounts.server_refused_since' => Schema::hasColumn('connected_accounts', 'server_refused_since'),
    ];
}

test('the agent API migration rolls back and runs again', function (): void {
    $migration = include database_path('migrations/2026_12_17_142828_add_agent_api_and_webhooks.php');
    restoreSchemaAfterTest(fn () => Schema::hasColumn('connected_accounts', 'server_refused_since') || $migration->up());

    $migration->down();
    resumeTestTransactionAfterSchemaChange();

    expect(agentApiSchema())->each->toBeFalse();

    $migration->up();
    resumeTestTransactionAfterSchemaChange();

    expect(agentApiSchema())->each->toBeTrue();
});
