<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The schema of the agent-ready API and MCP server: idempotency keys, MCP
     * read-only access, reply media, signed webhooks and the Bluesky server
     * refusal window. Two MySQL repairs the API needs run first: both are
     * guarded and do nothing once done, so a failure in them can be re-run.
     */
    public function up(): void
    {
        $this->fixMysqlOauthUserColumns();
        $this->addSingleInitialWorkspaceIndex();

        Schema::create('api_idempotency_keys', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            // `api_key:{id}` for REST, `mcp:{user}:{client}:{workspace}` for MCP.
            $table->string('scope');
            $table->string('key');
            $table->string('method', 10);
            $table->string('path');
            $table->char('request_hash', 64);
            $table->string('state', 16);
            $table->unsignedSmallInteger('response_status')->nullable();
            $table->json('response_headers')->nullable();
            $table->longText('response_body')->nullable();
            $table->timestamp('expires_at')->index();
            $table->timestamps();

            $table->unique(['scope', 'key']);
        });

        Schema::table('mcp_grant_workspaces', function (Blueprint $table): void {
            // McpAccess: 'full' or 'read_only'. Existing grants keep full access.
            $table->string('access', 16)->default('full')->after('workspace_id');
            $table->timestamp('last_used_at')->nullable()->after('access');
        });

        // Links an attachment to the outgoing comment reply that carried it, so
        // the upload prune stops treating sent reply media as abandoned.
        Schema::table('post_media', function (Blueprint $table): void {
            $table->foreignUuid('post_target_reply_id')->nullable()->after('direct_message_id')
                ->constrained('post_target_replies')->nullOnDelete();
            // Postgres does not auto-index foreign keys.
            $table->index('post_target_reply_id');
        });

        Schema::create('webhooks', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name');
            $table->text('url');
            $table->json('events');
            $table->text('secret');
            $table->text('previous_secret')->nullable();
            $table->timestamp('previous_secret_expires_at')->nullable();
            $table->timestamp('disabled_at')->nullable();
            $table->string('disabled_reason', 16)->nullable();
            $table->timestamp('first_failed_at')->nullable();
            $table->timestamp('last_delivered_at')->nullable();
            $table->timestamps();

            $table->index('workspace_id');
        });

        Schema::create('webhook_deliveries', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('webhook_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('workspace_id')->constrained()->cascadeOnDelete();
            $table->uuid('run_id');
            $table->string('event', 48);
            $table->longText('body');
            $table->string('status', 16);
            $table->unsignedInteger('attempts')->default(0);
            $table->unsignedSmallInteger('response_code')->nullable();
            $table->text('response_excerpt')->nullable();
            $table->text('error')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();

            $table->index(['webhook_id', 'created_at', 'id']);
            $table->index(['status', 'created_at']);
            $table->index('workspace_id');
        });

        // When the account's Bluesky server address was first refused, so one
        // bad DNS answer does not flip the account to needs-attention.
        Schema::table('connected_accounts', function (Blueprint $table): void {
            $table->timestamp('server_refused_since')->nullable()->after('refresh_failure_reason');
        });
    }

    /**
     * The OAuth user columns are not put back: `bigint` was never a correct
     * type for a UUID-keyed users table.
     */
    public function down(): void
    {
        Schema::table('connected_accounts', function (Blueprint $table): void {
            $table->dropColumn('server_refused_since');
        });

        Schema::dropIfExists('webhook_deliveries');
        Schema::dropIfExists('webhooks');

        Schema::table('post_media', function (Blueprint $table): void {
            // The foreign key goes first, or MySQL refuses to drop the index it
            // uses, and the index before the column, or SQLite refuses to
            // rebuild the table with a dangling index reference.
            $table->dropForeign(['post_target_reply_id']);
            $table->dropIndex(['post_target_reply_id']);
            $table->dropColumn('post_target_reply_id');
        });

        Schema::table('mcp_grant_workspaces', function (Blueprint $table): void {
            $table->dropColumn(['last_used_at', 'access']);
        });

        Schema::dropIfExists('api_idempotency_keys');

        $this->dropSingleInitialWorkspaceIndex();
    }

    /**
     * Passport's schema types `user_id` and the `oauth_clients` morph `owner_id`
     * as `bigint`, but this app keys users by UUID. 2026_07_11_000000 fixed that
     * on PostgreSQL only; MySQL refuses a UUID in a bigint column as well under
     * the strict mode this app's connection always turns on, so no API key or
     * MCP OAuth token could be issued there. The columns become what
     * `foreignUuid`/`uuidMorphs` make on this server, with their indexes kept.
     *
     * A row could only have been written with strict mode turned off, which
     * cut the UUID down to its leading digits: such a user_id names nobody, or
     * whichever user's id MySQL happens to compare equal to that number. Those
     * tokens, auth codes and device codes are deleted with their refresh tokens
     * rather than kept with a NULL user_id, because Passport takes a token
     * without a user for a client-credentials token. The API keys they backed
     * are marked revoked, so the settings page doesn't show them as working.
     * Clients have no owner in this app, so their owner is cleared.
     *
     * Each column is changed only while it is still `bigint`, so this is a
     * no-op on SQLite, on PostgreSQL and once it has run.
     */
    public function fixMysqlOauthUserColumns(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        if ($this->isBigint('oauth_access_tokens', 'user_id')) {
            $tokenIds = DB::table('oauth_access_tokens')->whereNotNull('user_id')->pluck('id');

            foreach ($tokenIds->chunk(500) as $chunk) {
                DB::table('oauth_refresh_tokens')->whereIn('access_token_id', $chunk)->delete();
                DB::table('api_keys')->whereIn('access_token_id', $chunk)->whereNull('revoked_at')->update(['revoked_at' => now()]);
                DB::table('oauth_access_tokens')->whereIn('id', $chunk)->delete();
            }

            Schema::table('oauth_access_tokens', function (Blueprint $table): void {
                $table->uuid('user_id')->nullable()->change();
            });
        }

        if ($this->isBigint('oauth_auth_codes', 'user_id')) {
            DB::table('oauth_auth_codes')->delete();

            Schema::table('oauth_auth_codes', function (Blueprint $table): void {
                $table->uuid('user_id')->change();
            });
        }

        if ($this->isBigint('oauth_device_codes', 'user_id')) {
            DB::table('oauth_device_codes')->whereNotNull('user_id')->delete();

            Schema::table('oauth_device_codes', function (Blueprint $table): void {
                $table->uuid('user_id')->nullable()->change();
            });
        }

        if ($this->isBigint('oauth_clients', 'owner_id')) {
            DB::table('oauth_clients')->whereNotNull('owner_id')->update(['owner_type' => null, 'owner_id' => null]);

            Schema::table('oauth_clients', function (Blueprint $table): void {
                $table->uuid('owner_id')->nullable()->change();
            });
        }
    }

    /**
     * Only one workspace may be the free initial one. 2026_07_03_110006 makes
     * the database hold that with a partial unique index, which MySQL lacks, so
     * there two first workspaces created at once could both be initial, and
     * Workspace::performInsert() never got the refusal it settles the race on.
     * MySQL 8 enforces it with a unique index on an expression that is NULL for
     * every other workspace.
     *
     * If a race already made several initial, the oldest stays initial, as the
     * backfill in 2026_07_03_110006 chose it, and each one demoted is logged:
     * with subscriptions on, it loses the free plan of the initial workspace.
     */
    public function addSingleInitialWorkspaceIndex(): void
    {
        if (! $this->takesExpressionIndex(DB::connection()) || Schema::hasIndex('workspaces', 'workspaces_single_initial')) {
            return;
        }

        $initialIds = DB::table('workspaces')->where('is_initial', true)->orderBy('created_at')->orderBy('id')->pluck('id');

        foreach ($initialIds->slice(1) as $demotedId) {
            DB::table('workspaces')->where('id', $demotedId)->update(['is_initial' => false]);
            Log::warning('A second initial workspace is no longer the initial one.', ['workspace_id' => $demotedId, 'initial_workspace_id' => $initialIds->first()]);
        }

        DB::statement('CREATE UNIQUE INDEX workspaces_single_initial ON workspaces ((CASE WHEN is_initial THEN 1 END))');
    }

    public function dropSingleInitialWorkspaceIndex(): void
    {
        if (DB::getDriverName() === 'mysql' && Schema::hasIndex('workspaces', 'workspaces_single_initial')) {
            DB::statement('DROP INDEX workspaces_single_initial ON workspaces');
        }
    }

    /**
     * Index key parts that are expressions came in MySQL 8.0.13. MariaDB, which
     * is often reached through the mysql driver, has none, so there and on an
     * older MySQL the index is skipped and only the app keeps the rule, as before.
     */
    public function takesExpressionIndex(Connection $connection): bool
    {
        return $connection instanceof MySqlConnection
            && $connection->getDriverName() === 'mysql'
            && ! $connection->isMaria()
            && version_compare($connection->getServerVersion(), '8.0.13', '>=');
    }

    private function isBigint(string $table, string $column): bool
    {
        return Schema::getColumnType($table, $column) === 'bigint';
    }
};
