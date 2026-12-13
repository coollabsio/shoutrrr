<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('connected_accounts', function (Blueprint $table): void {
            $table->boolean('block_links')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('connected_accounts', function (Blueprint $table): void {
            $table->dropColumn('block_links');
        });
    }
};
