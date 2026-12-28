<?php

namespace App\Mcp\Portfolio\Metrics;

use Closure;

/**
 * The table rows a metric counts or adds up.
 */
final class Rows
{
    /**
     * @param  Closure(): (\Illuminate\Database\Eloquent\Builder<*>|\Illuminate\Database\Query\Builder)  $query
     * @param  string|null  $at  The column that says when a row happened, or null when only the current state is known.
     * @param  string|null  $column  The column to add up, or to count different values of. Null counts rows.
     * @param  string|null  $currency  The column with each row's currency code. Null uses the metric's own currency.
     * @param  int  $sign  -1 when the column holds money going out as a positive number, or money coming in as a negative one.
     * @param  bool  $onDate  True when $at holds a date without a time. It counts as midnight UTC, like a date in a record.
     */
    public function __construct(
        public readonly Closure $query,
        public readonly ?string $at,
        public readonly ?string $column = null,
        public readonly ?string $currency = null,
        public readonly int $sign = 1,
        public readonly bool $onDate = false,
    ) {}
}
