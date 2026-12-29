<?php

namespace App\Mcp\Portfolio\Records;

use App\Mcp\Portfolio\Input;
use Closure;
use LogicException;

/**
 * A kind of record the app lets agents read, with every field it shows
 * written out one by one.
 */
final class RecordType
{
    /** @var array<string, Field> */
    public readonly array $fields;

    /**
     * @param  bool  $personal  True when the records are people, belong to a person, or were written by one.
     * @param  string  $defaultSort  A sortable field, "-" in front for newest or biggest first.
     * @param  Closure(): (\Illuminate\Database\Eloquent\Builder<*>|\Illuminate\Database\Query\Builder)  $query
     *                                                                                                           The records agents may see. A record it leaves out doesn't exist as far
     *                                                                                                           as they know. Select only the columns the fields need, and eager load.
     * @param  list<Field>  $fields
     * @param  string  $id  The id column, with its table if the query joins others.
     * @param  'integer'|'uuid'|'string'  $idType  An id must not say who a person is, so no emails, usernames or slugs made from names.
     */
    public function __construct(
        public readonly string $key,
        public readonly string $name,
        public readonly string $description,
        public readonly bool $personal,
        public readonly string $defaultSort,
        public readonly Closure $query,
        array $fields,
        public readonly string $id = 'id',
        public readonly string $idType = 'integer',
    ) {
        if (! Input::isKey($key)) {
            throw new LogicException("\"{$key}\" can't be a record type key.");
        }

        $byKey = [];

        foreach ($fields as $field) {
            if (isset($byKey[$field->key])) {
                throw new LogicException("The field {$field->key} is declared twice on {$key}.");
            }

            if (! $personal && ! in_array($field->masking(), ['none', 'text'], true)) {
                throw new LogicException("The record type {$key} masks {$field->key}, so it is personal.");
            }

            $byKey[$field->key] = $field;
        }

        $this->fields = $byKey;
        $sort = $byKey[ltrim($defaultSort, '-')] ?? null;

        if ($sort === null || ! $sort->isSortable()) {
            throw new LogicException("The default sort of {$key} is not one of its sortable fields.");
        }
    }

    /**
     * The attribute a row holds its id in.
     */
    public function idAttribute(): string
    {
        $parts = explode('.', $this->id);

        return $parts[count($parts) - 1];
    }

    /**
     * @param  callable(Field): bool  $test
     * @return list<string>
     */
    public function keysWhere(callable $test): array
    {
        return array_keys(array_filter($this->fields, $test));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'name' => $this->name,
            'description' => $this->description,
            'personal' => $this->personal,
            'default_sort' => $this->defaultSort,
            'fields' => array_map(fn (Field $field) => $field->toArray(), array_values($this->fields)),
        ];
    }
}
