<?php

declare(strict_types=1);

namespace App\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Throwable;

/**
 * Makes what a platform sends fit the columns we keep it in. Postgres and MySQL
 * refuse a string longer than its column, MySQL also a TEXT over 64 KiB and a
 * timestamp outside 1970-2038, and SQLite takes all of them, so an import that
 * does not fit them first fails on the first two only.
 */
final class StorableValue
{
    private const int STRING_CHARACTERS = 255;

    private const int TEXT_BYTES = 65_535;

    private const string EARLIEST_TIMESTAMP = '1970-01-01 00:00:01';

    private const string LATEST_TIMESTAMP = '2038-01-19 03:14:07';

    /**
     * A display string (name, handle) cut to the length of a `string` column. Counted
     * in code points, as both databases count them, so a name of combining marks is cut too.
     *
     * @return ($value is null ? null : string)
     */
    public static function string(?string $value): ?string
    {
        return $value === null ? null : mb_substr($value, 0, self::STRING_CHARACTERS);
    }

    /**
     * A body cut to what MySQL's TEXT holds, without splitting a character.
     *
     * @return ($value is null ? null : string)
     */
    public static function text(?string $value): ?string
    {
        return $value === null ? null : mb_strcut($value, 0, self::TEXT_BYTES, 'UTF-8');
    }

    /** A URL that does not fit a `string` column is dropped: a cut one would not load. */
    public static function url(?string $value): ?string
    {
        return $value === null || mb_strlen($value) > self::STRING_CHARACTERS ? null : $value;
    }

    /**
     * A platform date in UTC, the zone the timestamp columns are written in. One
     * later than $fetchedAt (a device clock running ahead, a device-set 2099) or one
     * no timestamp column can hold becomes $fetchedAt, so it neither sits at the top
     * of an inbox forever nor fails the row. Meant for a new row: a stored row keeps
     * the date it got then.
     */
    public static function timestamp(?CarbonInterface $value, CarbonInterface $fetchedAt): ?CarbonImmutable
    {
        if ($value === null) {
            return null;
        }

        $utc = $value->toImmutable()->utc();
        $fetchedAtUtc = $fetchedAt->toImmutable()->utc();

        return $utc->gt($fetchedAtUtc)
            || $utc->lt(CarbonImmutable::parse(self::EARLIEST_TIMESTAMP, 'UTC'))
            || $utc->gt(CarbonImmutable::parse(self::LATEST_TIMESTAMP, 'UTC'))
            ? $fetchedAtUtc
            : $utc;
    }

    /**
     * Whether the database refused the values of one row (SQLSTATE class 22, data
     * exception), which storing the same row again would repeat. A lost connection,
     * a deadlock or a bug is something else.
     */
    public static function isRefusedData(Throwable $e): bool
    {
        return $e instanceof QueryException && str_starts_with(self::sqlState($e), '22');
    }

    public static function sqlState(QueryException $e): string
    {
        return (string) ($e->errorInfo[0] ?? $e->getCode());
    }
}
