<?php

namespace App\Mcp\Portfolio\Records;

use App\Mcp\Portfolio\Sql;
use Illuminate\Contracts\Database\Query\Builder;

/**
 * Matches a whole record id, and nothing else, without the database ever
 * seeing a value its column can't hold.
 */
final class RecordId
{
    /**
     * @param  'integer'|'uuid'|'string'  $type
     */
    public static function where(Builder $query, string $column, string $type, string $id): void
    {
        $valid = match ($type) {
            'integer' => preg_match('/^(0|[1-9][0-9]*)$/D', $id) === 1 && filter_var($id, FILTER_VALIDATE_INT) !== false,
            'uuid' => preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D', $id) === 1,
            'string' => true,
        };

        match (true) {
            ! $valid => $query->whereRaw('1 = 0'),
            $type === 'integer' => $query->where($column, self::literal((int) $id)),
            default => $query->where($column, $id),
        };
    }

    /**
     * A whole number written into the SQL. As a bound value, Postgres would
     * fail on one that is too big for the column instead of not finding it.
     */
    public static function literal(int $number): Sql
    {
        return new Sql((string) $number);
    }
}
