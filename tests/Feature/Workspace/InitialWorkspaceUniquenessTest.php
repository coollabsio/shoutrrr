<?php

use App\Models\User;
use App\Models\Workspace;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Build a workspace the way a process that lost the race would: the `creating`
 * hook read an empty table, so it carries `is_initial = true` into the insert.
 */
function workspaceClaimingInitialFlag(): Workspace
{
    $workspace = new Workspace;

    $workspace->forceFill([
        'name' => 'Racing Workspace',
        'slug' => 'racing-workspace-'.Str::lower(Str::random(5)),
        'owner_id' => User::factory()->create()->id,
        'is_initial' => true,
    ]);

    return $workspace;
}

test('the first workspace on the instance is the initial one', function (): void {
    expect(Workspace::factory()->create()->is_initial)->toBeTrue()
        ->and(Workspace::factory()->create()->is_initial)->toBeFalse();
});

test('the database refuses a second initial workspace', function (): void {
    Workspace::factory()->create();
    $second = Workspace::factory()->create();

    expect(fn (): int => DB::table('workspaces')
        ->where('id', $second->id)
        ->update(['is_initial' => true]))
        ->toThrow(UniqueConstraintViolationException::class);
});

test('a workspace that loses the race for the initial flag is created as non-initial', function (): void {
    $winner = Workspace::factory()->create();

    $loser = workspaceClaimingInitialFlag();
    $loser->save();

    expect($loser->exists)->toBeTrue()
        ->and($loser->is_initial)->toBeFalse()
        ->and($winner->refresh()->is_initial)->toBeTrue()
        ->and(Workspace::where('is_initial', true)->count())->toBe(1);
});

test('losing the race inside a transaction leaves the transaction usable', function (): void {
    $winner = Workspace::factory()->create();

    DB::transaction(function (): void {
        workspaceClaimingInitialFlag()->save();

        // Would fail with SQLSTATE[25P02] on PostgreSQL if the losing insert had
        // aborted the surrounding transaction instead of rolling back a savepoint.
        Workspace::query()->count();
    });

    expect($winner->refresh()->is_initial)->toBeTrue()
        ->and(Workspace::where('is_initial', true)->count())->toBe(1)
        ->and(Workspace::count())->toBe(2);
});

test('on MySQL the index comes with the oldest of several initial workspaces kept initial', function (): void {
    $migration = include database_path('migrations/2026_12_17_142828_add_agent_api_and_webhooks.php');
    restoreSchemaAfterTest(fn () => $migration->addSingleInitialWorkspaceIndex());
    Log::spy();
    $migration->dropSingleInitialWorkspaceIndex();
    resumeTestTransactionAfterSchemaChange();
    $oldest = Workspace::factory()->create(['created_at' => now()->subDay()]);
    $newer = Workspace::factory()->create(['is_initial' => true]);

    $migration->addSingleInitialWorkspaceIndex();
    resumeTestTransactionAfterSchemaChange();

    expect($oldest->refresh()->is_initial)->toBeTrue()
        ->and($newer->refresh()->is_initial)->toBeFalse()
        ->and(fn (): int => DB::table('workspaces')->where('id', $newer->id)->update(['is_initial' => true]))
        ->toThrow(UniqueConstraintViolationException::class);
    Log::shouldHaveReceived('warning')->once()->with('A second initial workspace is no longer the initial one.', ['workspace_id' => $newer->id, 'initial_workspace_id' => $oldest->id]);
})->skip(fn (): bool => DB::getDriverName() !== 'mysql', 'SQLite and Postgres have the partial index from the start.');

test('the index is left out where MySQL cannot index an expression, and the app keeps the rule', function (string $driver, bool $maria, string $version, bool $indexed): void {
    $migration = include database_path('migrations/2026_12_17_142828_add_agent_api_and_webhooks.php');
    $connection = Mockery::mock(MySqlConnection::class);
    $connection->allows(['getDriverName' => $driver, 'isMaria' => $maria, 'getServerVersion' => $version]);

    expect($migration->takesExpressionIndex($connection))->toBe($indexed);
})->with([
    'MySQL 8.4' => ['mysql', false, '8.4.3', true],
    'MySQL 8.0.13' => ['mysql', false, '8.0.13', true],
    'MySQL 8.0.12' => ['mysql', false, '8.0.12', false],
    'MySQL 5.7' => ['mysql', false, '5.7.44', false],
    'MariaDB through the mysql driver' => ['mysql', true, '11.4.2', false],
    'MariaDB through its own driver' => ['mariadb', true, '11.4.2', false],
]);

test('the index migration changes nothing on a database it does not index', function (): void {
    $before = Workspace::factory()->create(['is_initial' => true]);
    $changes = 0;
    DB::listen(function () use (&$changes): void {
        $changes++;
    });

    (include database_path('migrations/2026_12_17_142828_add_agent_api_and_webhooks.php'))->addSingleInitialWorkspaceIndex();

    expect($changes)->toBe(0)->and($before->refresh()->is_initial)->toBeTrue();
})->skip(fn (): bool => DB::getDriverName() === 'mysql', 'MySQL 8 takes the index.');
