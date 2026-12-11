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
            $table->timestamp('last_used_at')->nullable()->after('access');
        });
    }

    public function down(): void
    {
        Schema::table('mcp_grant_workspaces', function (Blueprint $table): void {
            $table->dropColumn('last_used_at');
        });
    }
};
