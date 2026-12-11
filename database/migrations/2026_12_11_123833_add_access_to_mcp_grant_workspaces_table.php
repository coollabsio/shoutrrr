<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mcp_grant_workspaces', function (Blueprint $table): void {
            // McpAccess: 'full' or 'read_only'. Existing grants keep full access.
            $table->string('access', 16)->default('full')->after('workspace_id');
        });
    }

    public function down(): void
    {
        Schema::table('mcp_grant_workspaces', function (Blueprint $table): void {
            $table->dropColumn('access');
        });
    }
};
