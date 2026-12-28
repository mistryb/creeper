<?php

namespace App\Mcp\Portfolio\Records;

use App\Mcp\Portfolio\Input;
use App\Mcp\Portfolio\PortfolioException;
use App\Mcp\Portfolio\Sql;
use App\Mcp\Portfolio\Time;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Database\Query\Builder;

/**
 * Finds records. Only declared fields can be searched, filtered or sorted,
 * and a hidden column gets the same answer as one that doesn't exist.
 */
final class RecordReader
{
    private readonly Serializer $serializer;

    public function __construct(private readonly string $timezone)
    {
        $this->serializer = new Serializer($timezone);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{records: list<array<string, mixed>>, total: int, next_cursor: string|null}
     */
    public function search(RecordType $type, ?string $text, array $filters, ?string $sort, int $limit, ?string $cursor): array
    {
        $sort ??= $type->defaultSort;
        ksort($filters);

        $search = ['type' => $type->key, 'query' => $text, 'filters' => $filters, 'sort' => $sort, 'limit' => $limit];
        $offset = Cursor::decode($cursor, $search);
        $query = ($type->query)();

        if ($text !== null) {
            $this->matchText($query, $type, $text);
        }

        foreach ($filters as $key => $value) {
            $this->filter($query, $type, (string) $key, $value);
        }

        $total = (clone $query)->count();
        $this->sort($query, $type, $sort);

        // One more than asked for, to know whether there is another page.
        $rows = $query->offset($offset)->limit($limit + 1)->get();
        $records = [];

        foreach ($rows->take($limit) as $row) {
            $records[] = $this->serializer->record($type, $row, false);
        }

        $records = $this->serializer->fit($records);

        return [
            'records' => $records,
            'total' => max($total, 0),
            'next_cursor' => $rows->count() > count($records) ? Cursor::encode($offset + count($records), $search) : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function find(RecordType $type, string $id): array
    {
        $query = ($type->query)();
        RecordId::where($query, $type->id, $type->idType, $id);
        $row = $query->first();

        // Some databases ignore case when they compare.
        if ($row === null || (string) data_get($row, $type->idAttribute()) !== $id) {
            throw PortfolioException::notFound();
        }

        return $this->serializer->record($type, $row, true);
    }

    private function matchText(Builder $query, RecordType $type, string $text): void
    {
        $searchable = $type->keysWhere(fn (Field $field) => $field->isSearchable());

        if ($searchable === []) {
            throw PortfolioException::invalidInput('This record type has no searchable fields. Leave out "query".', 'query');
        }

        // % and _ are ordinary characters here.
        $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], Input::text($text, 'query')).'%';

        $query->where(function (Builder $query) use ($type, $searchable, $pattern) {
            foreach ($searchable as $key) {
                $column = $query->getGrammar()->wrap($type->fields[$key]->columnName());
                $query->whereRaw(new Sql("lower({$column}) like lower(?) escape '!'"), [$pattern], 'or');
            }
        });
    }

    private function filter(Builder $query, RecordType $type, string $key, mixed $value): void
    {
        $field = $type->fields[$key] ?? throw PortfolioException::unknownField($key, "filters.{$key}", $type->keysWhere(fn (Field $field) => $field->isFilterable()));

        if (! $field->isFilterable()) {
            throw PortfolioException::invalidInput("\"{$key}\" can't be filtered on.", "filters.{$key}", $type->keysWhere(fn (Field $field) => $field->isFilterable()));
        }

        if (in_array($field->type, ['date', 'datetime'], true)) {
            $this->filterTime($query, $field, $value);

            return;
        }

        $value = $this->filterValue($field, $value);

        if ($field->customFilter() !== null) {
            ($field->customFilter())($query, $value, $field->columnName());

            return;
        }

        $query->where($field->columnName(), is_int($value) ? RecordId::literal($value) : $value);
    }

    private function filterValue(Field $field, mixed $value): string|int|float|bool
    {
        $input = "filters.{$field->key}";

        [$valid, $wanted] = match ($field->type) {
            'boolean' => [is_bool($value), 'true or false'],
            'integer' => [is_int($value) || (is_float($value) && floor($value) === $value && abs($value) < 2 ** 53), 'a whole number'],
            'number' => [is_int($value) || is_float($value), 'a number'],
            default => [is_string($value), 'a string'],
        };

        if (! $valid) {
            throw PortfolioException::invalidInput("\"{$input}\" must be {$wanted}.", $input);
        }

        if ($field->allowedValues() !== null && ! in_array($value, $field->allowedValues(), true)) {
            throw PortfolioException::invalidInput("\"{$input}\" must be one of the allowed values.", $input, $field->allowedValues());
        }

        return match ($field->type) {
            'integer' => (int) $value,
            'number' => (float) $value,
            'boolean' => $value,
            default => Input::text($value, $input),
        };
    }

    private function filterTime(Builder $query, Field $field, mixed $value): void
    {
        $input = "filters.{$field->key}";

        if (! is_array($value) || array_diff(array_keys($value), ['start', 'end']) !== []) {
            throw PortfolioException::invalidInput("\"{$input}\" must be an object with \"start\", \"end\" or both.", $input, ['start', 'end']);
        }

        foreach (['start' => '>=', 'end' => '<'] as $bound => $operator) {
            if (! array_key_exists($bound, $value)) {
                continue;
            }

            if (! is_string($value[$bound])) {
                throw PortfolioException::invalidInput("\"{$input}.{$bound}\" must be a string.", "{$input}.{$bound}");
            }

            $time = Time::parse($value[$bound], "{$input}.{$bound}");
            $query->where($field->columnName(), $operator, $field->type === 'date' ? $this->day($time) : Time::stored($time, $this->timezone));
        }
    }

    /**
     * A date is its midnight, so a time later in the day means from the next date on.
     */
    private function day(CarbonImmutable $time): string
    {
        return ($time->equalTo($time->startOfDay()) ? $time : $time->addDay())->format('Y-m-d');
    }

    private function sort(Builder $query, RecordType $type, string $sort): void
    {
        $key = ltrim($sort, '-');
        $field = $type->fields[$key] ?? throw PortfolioException::unknownField($key, 'sort', $type->keysWhere(fn (Field $field) => $field->isSortable()));

        if (! $field->isSortable()) {
            throw PortfolioException::invalidInput("\"{$key}\" can't be sorted by.", 'sort', $type->keysWhere(fn (Field $field) => $field->isSortable()));
        }

        $direction = str_starts_with($sort, '-') ? 'desc' : 'asc';

        // Ties are broken by id, so pages don't overlap.
        $query->reorder($field->columnName(), $direction)->orderBy($type->id, $direction);
    }
}
