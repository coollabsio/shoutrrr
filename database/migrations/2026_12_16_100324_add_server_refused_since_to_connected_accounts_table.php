<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * When the account's Bluesky server address was first refused, so one bad
     * DNS answer does not flip the account to needs-attention.
     */
    public function up(): void
    {
        Schema::table('connected_accounts', function (Blueprint $table): void {
            $table->timestamp('server_refused_since')->nullable()->after('refresh_failure_reason');
        });
    }

    public function down(): void
    {
        Schema::table('connected_accounts', function (Blueprint $table): void {
            $table->dropColumn('server_refused_since');
        });
    }
};
