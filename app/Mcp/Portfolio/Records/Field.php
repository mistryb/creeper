<?php

namespace App\Mcp\Portfolio\Records;

use App\Mcp\Portfolio\Input;
use Closure;
use LogicException;

/**
 * One field of a record type. A masked field can't be made searchable,
 * filterable or sortable, because that would confirm its real value.
 */
final class Field
{
    private const SEARCHABLE = ['string', 'text', 'url'];

    private const FILTERABLE = ['string', 'integer', 'number', 'boolean', 'date', 'datetime', 'url', 'list'];

    private const SORTABLE = ['string', 'integer', 'number', 'boolean', 'date', 'datetime'];

    /** @var 'none'|'name'|'email'|'phone'|'text' */
    private string $masking = 'none';

    private bool $searchable = false;

    private bool $filterable = false;

    private bool $sortable = false;

    private bool $detailOnly = false;

    /** @var list<string>|null */
    private ?array $values = null;

    private ?string $column = null;

    private ?Closure $value = null;

    private ?Closure $filter = null;

    private function __construct(
        public readonly string $key,
        public readonly string $type,
        public readonly string $description,
    ) {
        if (! Input::isKey($key)) {
            throw new LogicException("\"{$key}\" can't be a field key.");
        }
    }

    public static function string(string $key, string $description): self
    {
        return new self($key, 'string', $description);
    }

    public static function text(string $key, string $description): self
    {
        return new self($key, 'text', $description);
    }

    public static function integer(string $key, string $description): self
    {
        return new self($key, 'integer', $description);
    }

    public static function number(string $key, string $description): self
    {
        return new self($key, 'number', $description);
    }

    public static function boolean(string $key, string $description): self
    {
        return new self($key, 'boolean', $description);
    }

    public static function date(string $key, string $description): self
    {
        return new self($key, 'date', $description);
    }

    public static function datetime(string $key, string $description): self
    {
        return new self($key, 'datetime', $description);
    }

    /**
     * An http(s) address. One with a password, signature or token in it is returned as null.
     */
    public static function url(string $key, string $description): self
    {
        return new self($key, 'url', $description);
    }

    /**
     * The value must be ['currency' => 'USD', 'amount_minor' => 1299] or null.
     */
    public static function money(string $key, string $description): self
    {
        return new self($key, 'money', $description);
    }

    /**
     * A list of strings.
     */
    public static function list(string $key, string $description): self
    {
        return new self($key, 'list', $description);
    }

    /**
     * The id of another record, stored as a number. It is a string like every
     * id, and can be filtered on.
     */
    public static function reference(string $key, string $description): self
    {
        return self::string($key, $description)
            ->filterable()
            ->filterUsing(fn ($query, string $id, string $column) => RecordId::where($query, $column, 'integer', $id));
    }

    /**
     * @param  'name'|'email'|'phone'|'text'  $how
     */
    public function masked(string $how): self
    {
        $this->masking = $how;

        return $this->checked();
    }

    public function searchable(): self
    {
        $this->searchable = true;

        return $this->checked();
    }

    public function filterable(): self
    {
        $this->filterable = true;

        return $this->checked();
    }

    /**
     * Only for a column that is never null.
     */
    public function sortable(): self
    {
        $this->sortable = true;

        return $this->checked();
    }

    /**
     * Left out of search_records, returned by get_record.
     */
    public function detailOnly(): self
    {
        $this->detailOnly = true;

        return $this;
    }

    /**
     * Every value the field can have. Filtering on any other is refused.
     *
     * @param  list<string>  $values
     */
    public function values(array $values): self
    {
        $this->values = $values;

        return $this->checked();
    }

    /**
     * The database column to search, filter and sort by, if it isn't the key.
     */
    public function column(string $column): self
    {
        $this->column = $column;

        return $this;
    }

    /**
     * How to read the value from a row, if it isn't the attribute named by the key.
     *
     * @param  Closure(mixed): mixed  $value
     */
    public function value(Closure $value): self
    {
        $this->value = $value;

        return $this;
    }

    /**
     * How to filter, when a plain "column equals value" doesn't do it. Needed for a list.
     *
     * @param  Closure(mixed, mixed, string): mixed  $filter  Given the query, the checked value and the column.
     */
    public function filterUsing(Closure $filter): self
    {
        $this->filter = $filter;

        return $this;
    }

    public function isSearchable(): bool
    {
        return $this->searchable;
    }

    public function isFilterable(): bool
    {
        return $this->filterable;
    }

    public function isSortable(): bool
    {
        return $this->sortable;
    }

    public function isDetailOnly(): bool
    {
        return $this->detailOnly;
    }

    /**
     * @return 'none'|'name'|'email'|'phone'|'text'
     */
    public function masking(): string
    {
        return $this->masking;
    }

    /**
     * @return list<string>|null
     */
    public function allowedValues(): ?array
    {
        return $this->values;
    }

    public function columnName(): string
    {
        return $this->column ?? $this->key;
    }

    public function customFilter(): ?Closure
    {
        return $this->filter;
    }

    public function read(mixed $row): mixed
    {
        return $this->value === null ? data_get($row, $this->key) : ($this->value)($row);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'type' => $this->type,
            'description' => $this->description,
            'masking' => $this->masking,
            'searchable' => $this->searchable,
            'filterable' => $this->filterable,
            'sortable' => $this->sortable,
            'detail_only' => $this->detailOnly,
            ...$this->values === null ? [] : ['values' => $this->values],
        ];
    }

    private function checked(): self
    {
        $masked = $this->masking !== 'none';

        if ($masked && ($this->searchable || $this->filterable || $this->sortable || $this->values !== null)) {
            throw new LogicException("The field {$this->key} is masked, so it can't be searched, filtered, sorted or list its values.");
        }

        if ($masked && ! in_array($this->type, ['string', 'text'], true)) {
            throw new LogicException("The field {$this->key} is a {$this->type}, which can't be masked.");
        }

        foreach ([[$this->searchable, self::SEARCHABLE], [$this->filterable, self::FILTERABLE], [$this->sortable, self::SORTABLE]] as [$used, $types]) {
            if ($used && ! in_array($this->type, $types, true)) {
                throw new LogicException("The field {$this->key} is a {$this->type}, which can't be used that way.");
            }
        }

        return $this;
    }
}
