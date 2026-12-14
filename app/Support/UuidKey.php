<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Looks up a model by an id a client sent. Postgres refuses to compare a uuid
 * column with anything that isn't a UUID, so a malformed id must not reach the
 * query: here it finds nothing, as an unknown id does.
 *
 * Ids in a request's fields are checked by the `uuid` validation rule instead,
 * and those in a cursor by ApiCursor.
 */
final class UuidKey
{
    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return TModel|null
     */
    public static function find(Builder $query, string $id): ?Model
    {
        return Str::isUuid($id) ? $query->whereKey($id)->first() : null;
    }
}
