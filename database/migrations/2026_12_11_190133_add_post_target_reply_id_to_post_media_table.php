<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Links an attachment to the outgoing comment reply that carried it, so the
     * upload prune stops treating sent reply media as abandoned.
     */
    public function up(): void
    {
        Schema::table('post_media', function (Blueprint $table): void {
            $table->foreignUuid('post_target_reply_id')->nullable()->after('direct_message_id')
                ->constrained('post_target_replies')->nullOnDelete();
            // Postgres does not auto-index foreign keys.
            $table->index('post_target_reply_id');
        });
    }

    public function down(): void
    {
        Schema::table('post_media', function (Blueprint $table): void {
            // Drop the explicit index before the column, or SQLite refuses to
            // rebuild the table with a dangling index reference.
            $table->dropIndex(['post_target_reply_id']);
            $table->dropConstrainedForeignId('post_target_reply_id');
        });
    }
};
