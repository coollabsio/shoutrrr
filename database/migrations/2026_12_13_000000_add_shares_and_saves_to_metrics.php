<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['post_targets', 'post_target_metrics'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->unsignedBigInteger('shares')->default(0);
                $table->unsignedBigInteger('saves')->default(0);
            });
        }

        $this->moveFacebook('reposts', 'shares');
    }

    public function down(): void
    {
        $this->moveFacebook('shares', 'reposts');

        foreach (['post_targets', 'post_target_metrics'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropColumn(['shares', 'saves']);
            });
        }
    }

    /**
     * @param  literal-string  $from
     */
    private function moveFacebook(string $from, string $to): void
    {
        $facebook = DB::table('post_targets')->where('platform', 'facebook');
        $move = [$to => DB::raw($from), $from => 0];

        DB::table('post_target_metrics')->whereIn('post_target_id', (clone $facebook)->select('id'))->update($move);
        $facebook->update($move);
    }
};
