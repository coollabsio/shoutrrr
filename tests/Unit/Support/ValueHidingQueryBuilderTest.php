<?php

declare(strict_types=1);

use App\Models\Webhook;
use Illuminate\Database\ConcurrencyErrorDetector;
use Illuminate\Database\LostConnectionDetector;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
 * What the driver said, as the real driver says it, thrown by the next query of
 * a model that hides query values.
 */

function faultOfHidingQuery(string $driverMessage, string $sqlState): QueryException
{
    $webhook = Webhook::factory()->create();
    $driverFault = new PDOException($driverMessage);
    $driverFault->errorInfo = [$sqlState, 7, $driverMessage];
    DB::beforeExecuting(function (string $sql, array $bindings) use ($driverFault): void {
        throw new QueryException(DB::getName(), $sql, $bindings, $driverFault);
    });

    return rescue(fn () => Webhook::query()->whereKey($webhook->id)->update(['name' => 'url-secret']), fn (Throwable $e): Throwable => $e, report: false);
}

test('a Postgres connection the server ended is still recognised as lost', function (): void {
    // libpq puts what Laravel recognises on the second line.
    $fault = faultOfHidingQuery("SQLSTATE[57P01]: Admin shutdown: 7 FATAL:  terminating connection due to administrator command\nserver closed the connection unexpectedly\n\tThis probably means the server terminated abnormally\n\tbefore or while processing the request.", '57P01');

    expect((new LostConnectionDetector)->causedByLostConnection($fault))->toBeTrue()
        ->and($fault->getMessage())->toContain('terminating connection due to administrator command')
        ->not->toContain('url-secret');
});

test('what Postgres adds after the error stays hidden', function (string $driverMessage, string $sqlState): void {
    $fault = faultOfHidingQuery($driverMessage, $sqlState);

    expect((new LostConnectionDetector)->causedByLostConnection($fault) || (new ConcurrencyErrorDetector)->causedByConcurrencyError($fault))->toBeTrue()
        ->and($fault->getMessage())->not->toContain('url-secret')->not->toContain('DETAIL');
})->with([
    'a lost connection' => ["SQLSTATE[08006]: Connection failure: 7 server closed the connection unexpectedly\nDETAIL:  Key (name)=(url-secret) already exists.", '08006'],
    'a deadlock' => ["SQLSTATE[40P01]: Deadlock detected: 7 ERROR:  deadlock detected\nDETAIL:  Process 1 waits for ShareLock on transaction 2; blocked by process 3.\nHINT:  See server log for query details.\nCONTEXT:  while updating tuple (0,1) in relation \"webhooks\" url-secret", '40P01'],
]);

test('a connection that could not be made keeps its cause', function (string $driverMessage, string $sqlState, string $cause): void {
    $fault = faultOfHidingQuery($driverMessage, $sqlState);

    expect($fault->getMessage())->toContain($cause)->not->toContain('url-secret');
})->with([
    'Postgres' => ['SQLSTATE[08006] [7] connection to server at "db" (10.0.0.5), port 5432 failed: FATAL:  database "shoutrrr" does not exist', '08006', 'database "shoutrrr" does not exist'],
    'MySQL' => ["SQLSTATE[HY000] [1049] Unknown database 'shoutrrr'", 'HY000', "Unknown database 'shoutrrr'"],
]);
