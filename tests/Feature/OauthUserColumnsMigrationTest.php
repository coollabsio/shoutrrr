<?php

declare(strict_types=1);

use App\Models\ApiKey;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
 * Passport made the user columns bigint, but users are keyed by UUID, which a
 * strict MySQL refuses in them. Here the columns are put back the way the
 * released migration left them, with rows only a server without strict mode
 * could have kept: the UUID cut down to its leading digits.
 */

/** @return array<string, string> the type of each column the fix changes */
function oauthUserColumnTypes(): array
{
    $types = [];

    foreach (['oauth_access_tokens' => 'user_id', 'oauth_auth_codes' => 'user_id', 'oauth_device_codes' => 'user_id', 'oauth_clients' => 'owner_id'] as $table => $column) {
        $types["{$table}.{$column}"] = collect(Schema::getColumns($table))->firstWhere('name', $column)['type'];
    }

    return $types;
}

function insertOauthToken(string $id, ?int $userId, string $clientId): void
{
    DB::table('oauth_access_tokens')->insert(['id' => $id, 'user_id' => $userId, 'client_id' => $clientId, 'revoked' => false, 'created_at' => now(), 'updated_at' => now()]);
}

test('MySQL user columns become UUIDs and rows naming nobody are dropped', function (): void {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create();
    $clientId = (string) Str::uuid();
    $migration = include database_path('migrations/2026_12_17_142828_add_agent_api_and_webhooks.php');
    restoreSchemaAfterTest(fn () => $migration->fixMysqlOauthUserColumns());

    foreach (['oauth_access_tokens' => 'null', 'oauth_auth_codes' => 'not null', 'oauth_device_codes' => 'null', 'oauth_clients' => 'null'] as $table => $null) {
        $column = $table === 'oauth_clients' ? 'owner_id' : 'user_id';
        DB::statement("alter table {$table} modify {$column} bigint unsigned {$null}");
    }
    resumeTestTransactionAfterSchemaChange();

    DB::table('oauth_clients')->insert(['id' => $clientId, 'owner_type' => User::class, 'owner_id' => 1, 'name' => 'c', 'redirect_uris' => '[]', 'grant_types' => '[]', 'revoked' => false]);
    insertOauthToken('cut-short', 1, $clientId);
    insertOauthToken('client-credentials', null, $clientId);
    DB::table('oauth_refresh_tokens')->insert(['id' => 'refresh', 'access_token_id' => 'cut-short', 'revoked' => false]);
    DB::table('oauth_auth_codes')->insert(['id' => 'code', 'user_id' => 1, 'client_id' => $clientId, 'revoked' => false]);
    DB::table('oauth_device_codes')->insert(['id' => 'approved', 'user_id' => 1, 'client_id' => $clientId, 'user_code' => 'ABCD1234', 'scopes' => '[]', 'revoked' => false]);
    DB::table('oauth_device_codes')->insert(['id' => 'pending', 'user_id' => null, 'client_id' => $clientId, 'user_code' => 'EFGH5678', 'scopes' => '[]', 'revoked' => false]);
    $key = ApiKey::factory()->create(['workspace_id' => $workspace->id, 'user_id' => $user->id, 'access_token_id' => 'cut-short']);

    $migration->fixMysqlOauthUserColumns();
    resumeTestTransactionAfterSchemaChange();

    expect(oauthUserColumnTypes())->each->toBe('char(36)')
        ->and(collect(Schema::getIndexes('oauth_access_tokens'))->pluck('columns')->all())->toContain(['user_id'])
        ->and(collect(Schema::getIndexes('oauth_auth_codes'))->pluck('columns')->all())->toContain(['user_id'])
        ->and(collect(Schema::getIndexes('oauth_device_codes'))->pluck('columns')->all())->toContain(['user_id'])
        ->and(collect(Schema::getIndexes('oauth_clients'))->pluck('columns')->all())->toContain(['owner_type', 'owner_id'])
        ->and(DB::table('oauth_access_tokens')->pluck('id')->all())->toBe(['client-credentials'])
        ->and(DB::table('oauth_refresh_tokens')->count())->toBe(0)
        ->and(DB::table('oauth_auth_codes')->count())->toBe(0)
        ->and(DB::table('oauth_device_codes')->pluck('id')->all())->toBe(['pending'])
        ->and(DB::table('oauth_clients')->where('id', $clientId)->first(['owner_type', 'owner_id']))->toEqual((object) ['owner_type' => null, 'owner_id' => null])
        ->and($key->fresh()->revoked_at)->not->toBeNull();

    $changes = 0;
    DB::listen(function (QueryExecuted $query) use (&$changes): void {
        $changes += (int) ! str_starts_with(strtolower($query->sql), 'select');
    });
    $migration->fixMysqlOauthUserColumns();

    expect($changes)->toBe(0);

    [, , $token] = issuedKey();
    $this->withToken($token)->getJson('/api/v1/account-sets')->assertOk();
})->skip(fn (): bool => DB::getDriverName() !== 'mysql', 'The released migration made these columns UUIDs on SQLite and the Postgres fix did on Postgres.');

test('the fix leaves the user columns alone where they already take a UUID', function (): void {
    $before = oauthUserColumnTypes();
    $changes = 0;
    DB::listen(function (QueryExecuted $query) use (&$changes): void {
        $changes += (int) ! str_starts_with(strtolower($query->sql), 'select');
    });

    (include database_path('migrations/2026_12_17_142828_add_agent_api_and_webhooks.php'))->fixMysqlOauthUserColumns();

    expect($changes)->toBe(0)
        ->and(oauthUserColumnTypes())->toBe($before);
});
