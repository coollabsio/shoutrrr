<?php

declare(strict_types=1);

namespace App\Support;

use DateTimeImmutable;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Checks an incoming keyset cursor before it reaches `cursorPaginate()`.
 *
 * Laravel decodes any cursor it can and trusts its contents: one with other
 * keys (another list's cursor) throws inside the paginator, a well-keyed one
 * with a garbage value reaches the database as a bad timestamp, and an
 * undecodable one silently restarts at the first page. Each list instead
 * names its keyset columns, and anything that does not carry exactly those,
 * each well-formed, is a validation error on `cursor`.
 */
final class ApiCursor
{
    public const string TIMESTAMP = 'timestamp';

    /** A timestamp column that may be null in the stored row. */
    public const string NULLABLE_TIMESTAMP = 'nullable_timestamp';

    public const string UUID = 'uuid';

    public const string MESSAGE = 'This cursor was not issued by this list.';

    /**
     * @param  array<string, self::TIMESTAMP|self::NULLABLE_TIMESTAMP|self::UUID>  $columns  keyset column => kind
     * @return string|null the cursor, unchanged, or null when none was given
     *
     * @throws ValidationException
     */
    public static function check(?string $cursor, array $columns): ?string
    {
        if ($cursor === null || $cursor === '') {
            return null;
        }

        $decoded = Cursor::fromEncoded($cursor);

        if (! $decoded instanceof Cursor) {
            self::reject();
        }

        // The direction flag comes straight from the client's JSON.
        $parameters = $decoded->toArray();

        if (! is_bool($parameters['_pointsToNextItems'] ?? null)) {
            self::reject();
        }

        unset($parameters['_pointsToNextItems']);

        if (array_diff_key($parameters, $columns) !== [] || array_diff_key($columns, $parameters) !== []) {
            self::reject();
        }

        foreach ($columns as $column => $kind) {
            if (! self::wellFormed($parameters[$column], $kind)) {
                self::reject();
            }
        }

        return $cursor;
    }

    private static function wellFormed(mixed $value, string $kind): bool
    {
        if ($kind === self::UUID) {
            return is_string($value) && Str::isUuid($value);
        }

        if ($value === null) {
            return $kind === self::NULLABLE_TIMESTAMP;
        }

        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}(\.\d{1,6})?(Z|[+-]\d{2}:?\d{2})?$/', $value) !== 1) {
            return false;
        }

        // Rejects impossible dates the pattern lets through, e.g. 2026-02-31.
        $date = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', substr(str_replace('T', ' ', $value), 0, 19));

        return $date !== false && $date->format('Y-m-d H:i:s') === substr(str_replace('T', ' ', $value), 0, 19);
    }

    /**
     * @throws ValidationException
     */
    private static function reject(): never
    {
        throw ValidationException::withMessages(['cursor' => self::MESSAGE]);
    }
}
