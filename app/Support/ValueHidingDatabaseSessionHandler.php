<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Session\DatabaseSessionHandler;

/**
 * The database session driver, with the values kept out of its query faults.
 * Those values are the session id and the whole session, which holds what is
 * flashed for one-time display: a new API key, a webhook's signing secret.
 * Laravel's handler queries the connection directly, past the models that
 * hide their values, so it gets the same builder here.
 */
final class ValueHidingDatabaseSessionHandler extends DatabaseSessionHandler
{
    protected function getQuery(): Builder
    {
        return (new ValueHidingQueryBuilder($this->connection))->from($this->table)->useWritePdo();
    }
}
