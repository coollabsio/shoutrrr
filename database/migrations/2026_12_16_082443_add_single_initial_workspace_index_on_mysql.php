<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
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
    public function up(): void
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

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql' && Schema::hasIndex('workspaces', 'workspaces_single_initial')) {
            DB::statement('DROP INDEX workspaces_single_initial ON workspaces');
        }
    }
};
