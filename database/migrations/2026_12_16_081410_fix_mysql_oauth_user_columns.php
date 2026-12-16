<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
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
     * Each column is changed only while it is still `bigint`, so the migration
     * is a no-op on SQLite, on PostgreSQL and once it has run.
     */
    public function up(): void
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
     * The columns are not put back: `bigint` was never a correct type for a
     * UUID-keyed users table.
     */
    public function down(): void {}

    private function isBigint(string $table, string $column): bool
    {
        return Schema::getColumnType($table, $column) === 'bigint';
    }
};
