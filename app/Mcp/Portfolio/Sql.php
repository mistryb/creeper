<?php

namespace App\Mcp\Portfolio;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Grammar;

/**
 * SQL put together at run time. It may hold only wrapped column names from
 * the app's own definition and whole numbers. Anything else a caller sent
 * belongs in a binding.
 */
final class Sql implements Expression
{
    public function __construct(private readonly string $sql) {}

    public function getValue(Grammar $grammar): string
    {
        return $this->sql;
    }
}
