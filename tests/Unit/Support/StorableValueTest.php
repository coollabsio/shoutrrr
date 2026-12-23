<?php

declare(strict_types=1);

use App\Support\StorableValue;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;

function queryFailure(string $sqlState, int $driverCode): QueryException
{
    $driverError = new PDOException("SQLSTATE[{$sqlState}]");
    $driverError->errorInfo = [$sqlState, $driverCode, 'driver message'];

    return new QueryException('testing', 'insert', [], $driverError);
}

test('only a data error is taken as a refused row', function (Throwable $e, bool $refused) {
    expect(StorableValue::isRefusedData($e))->toBe($refused);
})->with([
    'value too long (Postgres, MySQL)' => [fn () => queryFailure('22001', 1406), true],
    'date out of range (MySQL)' => [fn () => queryFailure('22007', 1292), true],
    'deadlock' => [fn () => queryFailure('40001', 1213), false],
    'connection lost' => [fn () => queryFailure('08006', 7), false],
    'unique violation' => [fn () => queryFailure('23505', 7), false],
    'general error' => [fn () => queryFailure('HY000', 2006), false],
    'not a query' => [fn () => new RuntimeException('bug'), false],
]);

test('a date no timestamp column can hold is replaced, others are kept', function () {
    $instead = CarbonImmutable::parse('2026-12-16 12:00:00');

    expect(StorableValue::timestamp(CarbonImmutable::parse('2099-01-01'), $instead))->toEqual($instead);
    expect(StorableValue::timestamp(CarbonImmutable::parse('1960-01-01'), $instead))->toEqual($instead);
    expect(StorableValue::timestamp(CarbonImmutable::parse('2026-06-01 10:00:00'), $instead))->toEqual(CarbonImmutable::parse('2026-06-01 10:00:00'));
    expect(StorableValue::timestamp(null, $instead))->toBeNull();
    expect(StorableValue::timestamp(CarbonImmutable::parse('2026-12-16 12:05:00'), $instead))->toEqual($instead);
});

test('text is cut at a character boundary within 64 KiB', function () {
    $cut = StorableValue::text(str_repeat('😀', 20_000));

    expect(strlen((string) $cut))->toBe(65_532)
        ->and(mb_check_encoding((string) $cut, 'UTF-8'))->toBeTrue();
});

test('a date with an offset is kept as the same moment in UTC, as the columns store it', function () {
    $stored = StorableValue::timestamp(CarbonImmutable::parse('2026-12-16T10:00:00+09:00'), CarbonImmutable::parse('2026-12-16 12:00:00'));

    expect($stored?->format('Y-m-d H:i:s e'))->toBe('2026-12-16 01:00:00 UTC');
});
