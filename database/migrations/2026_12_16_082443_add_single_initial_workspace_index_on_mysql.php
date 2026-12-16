<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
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
     * backfill in 2026_07_03_110006 chose it.
     */
    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql' || Schema::hasIndex('workspaces', 'workspaces_single_initial')) {
            return;
        }

        $oldestInitialId = DB::table('workspaces')->where('is_initial', true)->orderBy('created_at')->orderBy('id')->value('id');

        if ($oldestInitialId !== null) {
            DB::table('workspaces')->where('is_initial', true)->where('id', '!=', $oldestInitialId)->update(['is_initial' => false]);
        }

        DB::statement('CREATE UNIQUE INDEX workspaces_single_initial ON workspaces ((CASE WHEN is_initial THEN 1 END))');
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql' && Schema::hasIndex('workspaces', 'workspaces_single_initial')) {
            DB::statement('DROP INDEX workspaces_single_initial ON workspaces');
        }
    }
};
