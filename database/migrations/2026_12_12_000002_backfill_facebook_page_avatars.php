<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('connected_accounts')
            ->where('platform', 'facebook')
            ->whereNull('avatar_url')
            ->eachById(fn (object $account) => DB::table('connected_accounts')
                ->where('id', $account->id)
                ->update(['avatar_url' => sprintf('https://graph.facebook.com/%s/picture?type=large', $account->remote_account_id)]));
    }
};
