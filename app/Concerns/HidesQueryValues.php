<?php

declare(strict_types=1);

namespace App\Concerns;

use App\Support\ValueHidingQueryBuilder;

/**
 * For a model whose columns must not end up in a log: when one of its queries
 * fails, the exception leaves out the values.
 */
trait HidesQueryValues
{
    protected function newBaseQueryBuilder(): ValueHidingQueryBuilder
    {
        $connection = $this->getConnection();

        return new ValueHidingQueryBuilder($connection, $connection->getQueryGrammar(), $connection->getPostProcessor());
    }
}
