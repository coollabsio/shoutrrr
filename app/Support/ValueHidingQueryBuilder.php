<?php

declare(strict_types=1);

namespace App\Support;

use App\Exceptions\ValuesHiddenException;
use Closure;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\DetectsLostConnections;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/**
 * A query builder whose exceptions never show the values of the query. Laravel
 * writes them into the message, from where they reach the log, Sentry and the
 * failed_jobs table, and the driver may quote the row as well. What is thrown
 * instead has the same type and codes, the SQL with its placeholders, and the
 * ids of the rows. It is replaced here, where it is first thrown, so nothing
 * that reports, stores or chains it can see the original.
 *
 * Models get it through HidesQueryValues. It covers what Eloquent runs for them;
 * cursor(), insertGetId() and the insert-from-a-query methods are left as they are.
 */
final class ValueHidingQueryBuilder extends Builder
{
    use DetectsConcurrencyErrors;
    use DetectsLostConnections;

    /** Columns whose values are shown, when they are UUIDs. */
    private const array ID_COLUMNS = ['id', 'webhook_id', 'workspace_id'];

    public function exists(): bool
    {
        return $this->hidingValues(fn (): bool => parent::exists());
    }

    /**
     * @param  array<array-key, mixed>  $values
     */
    public function insert(array $values): bool
    {
        return $this->hidingValues(fn (): bool => parent::insert($values), $values);
    }

    /**
     * @param  array<array-key, mixed>  $values
     */
    public function insertOrIgnore(array $values): int
    {
        return $this->hidingValues(fn (): int => parent::insertOrIgnore($values), $values);
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @param  non-empty-array<int, non-empty-string>|non-empty-string  $uniqueBy
     * @param  array<array-key, mixed>|null  $update
     */
    public function upsert(array $values, array|string $uniqueBy, ?array $update = null): int
    {
        return $this->hidingValues(fn (): int => parent::upsert($values, $uniqueBy, $update), $values);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public function update(array $values): int
    {
        return $this->hidingValues(fn (): int => parent::update($values));
    }

    public function delete(mixed $id = null): int
    {
        return $this->hidingValues(fn (): int => parent::delete($id));
    }

    /**
     * @return array<array-key, mixed>
     */
    protected function runSelect(): array
    {
        return $this->hidingValues(fn (): array => parent::runSelect());
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $query
     * @param  array<array-key, mixed>  $row
     * @return TResult
     */
    private function hidingValues(Closure $query, array $row = []): mixed
    {
        try {
            return $query();
        } catch (QueryException $e) {
            throw $this->withoutValues($e, $row);
        }
    }

    /**
     * @param  array<array-key, mixed>  $row
     */
    private function withoutValues(QueryException $e, array $row): QueryException
    {
        $hidden = new ($e::class)(
            $e->getConnectionName(),
            $e->getSql(),
            [],
            new ValuesHiddenException($this->describe($e, $row), $e),
            $e->getConnectionDetails(),
            $e->readWriteType,
            true,
        );

        if ($e instanceof UniqueConstraintViolationException && $hidden instanceof UniqueConstraintViolationException) {
            $hidden->setIndex($e->index)->setColumns($e->columns);
        }

        return $hidden;
    }

    /**
     * @param  array<array-key, mixed>  $row
     */
    private function describe(QueryException $e, array $row): string
    {
        $driverFault = $e->getPrevious();
        $driverMessage = (string) $driverFault?->getMessage();
        $ids = [];

        foreach ($this->ids($row) as $column => $id) {
            $ids[] = "{$column} {$id}";
        }

        // Laravel recognises a deadlock and a lost connection by the driver's words, and
        // operators need to know why a connection failed, which ran no query at all.
        $reason = $driverFault !== null && ($this->failedToConnect($driverMessage) || $this->causedByConcurrencyError($driverFault) || $this->causedByLostConnection($driverFault))
            ? $this->withoutAppendedFields($driverMessage)
            : 'SQLSTATE['.($e->errorInfo[0] ?? $e->getCode()).'], driver error '.($e->errorInfo[1] ?? 'unknown');

        return "{$reason}, values hidden".($ids === [] ? '' : ', '.implode(', ', $ids));
    }

    /**
     * PDO words a failure to connect "SQLSTATE[08006] [7] ...", and one of a
     * query "SQLSTATE[08006]: Connection failure: 7 ...".
     */
    private function failedToConnect(string $driverMessage): bool
    {
        return preg_match('/^SQLSTATE\[\w{5}] \[\d+] /', $driverMessage) === 1;
    }

    /**
     * The driver's words up to the fields Postgres appends to an error on lines
     * of their own, where it quotes the row ("DETAIL:  Failing row contains"),
     * the query and its context. The lines before them stay: libpq adds what
     * Laravel recognises a lost connection by there ("server closed the
     * connection unexpectedly").
     */
    private function withoutAppendedFields(string $driverMessage): string
    {
        return preg_match('/^(?:DETAIL|HINT|QUERY|CONTEXT|WHERE|STATEMENT|LOCATION|LINE \d+):/m', $driverMessage, $field, PREG_OFFSET_CAPTURE) === 1
            ? rtrim(substr($driverMessage, 0, $field[0][1]))
            : $driverMessage;
    }

    /**
     * The ids the query names, in its conditions or in the row it inserts.
     *
     * @param  array<array-key, mixed>  $row
     * @return array<string, string>
     */
    private function ids(array $row): array
    {
        foreach ($this->wheres as $where) {
            if ($where['type'] === 'Basic' && $where['operator'] === '=' && is_string($where['column'])) {
                $row[Str::afterLast($where['column'], '.')] = $where['value'];
            }
        }

        return array_filter(Arr::only($row, self::ID_COLUMNS), static fn (mixed $id): bool => is_string($id) && Str::isUuid($id));
    }
}
