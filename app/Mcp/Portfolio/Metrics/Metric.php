<?php

namespace App\Mcp\Portfolio\Metrics;

use App\Mcp\Portfolio\Input;
use App\Mcp\Portfolio\Time;
use Carbon\CarbonImmutable;
use Closure;
use LogicException;

/**
 * One metric an app reports, and the rows it is read from. Start with
 * count() or money(), then say how it adds up:
 *
 *   sum()              things that happened in the period
 *   distinct()         different things seen in the period
 *   snapshot()         how many there were at the end of the period
 *   currentSnapshot()  the same, when only the state right now is stored
 *   unavailable()      the app can't answer, and why
 *
 * MetricReader works out the totals and the time buckets from that.
 */
final class Metric
{
    private ?string $aggregation = null;

    private bool $currentOnly = false;

    private ?CarbonImmutable $availableFrom = null;

    /** @var list<Rows> */
    private array $rows = [];

    private ?string $reason = null;

    private ?string $message = null;

    /** @var (Closure(): bool)|null */
    private ?Closure $mayShow = null;

    private string $withheldMessage = '';

    private function __construct(
        public readonly string $key,
        public readonly string $name,
        public readonly string $definition,
        public readonly string $unit,
        public readonly string $currency = '',
        public readonly int|float $storedPerMinorUnit = 1,
    ) {
        if (! Input::isKey($key)) {
            throw new LogicException("\"{$key}\" can't be a metric key.");
        }
    }

    public static function count(string $key, string $name, string $definition): self
    {
        return new self($key, $name, $definition, 'count');
    }

    /**
     * @param  string  $currency  The app's default currency, used for rows without a currency of their own.
     * @param  int|float  $storedPerMinorUnit  How many stored units make one cent: 1 if amounts are stored in cents, 0.01 if in dollars.
     */
    public static function money(string $key, string $name, string $definition, string $currency, int|float $storedPerMinorUnit = 1): self
    {
        return new self($key, $name, $definition, 'money', $currency, $storedPerMinorUnit);
    }

    /**
     * Rows that happened in the period, counted, or added up for money. Call
     * it again to add another table, such as refunds with a sign of -1.
     *
     * @param  Closure(): (\Illuminate\Database\Eloquent\Builder<*>|\Illuminate\Database\Query\Builder)  $query
     */
    public function sum(Closure $query, string $at, ?string $column = null, ?string $currency = null, int $sign = 1): self
    {
        return $this->read('sum', new Rows($query, $at, $column, $currency, $sign));
    }

    /**
     * How many different values of a column were seen in the period. Set
     * $currentOnly when each value keeps only its latest time, such as one
     * last_seen_at per user.
     *
     * @param  Closure(): (\Illuminate\Database\Eloquent\Builder<*>|\Illuminate\Database\Query\Builder)  $query
     */
    public function distinct(Closure $query, string $at, string $column, bool $currentOnly = false): self
    {
        $this->currentOnly = $currentOnly;

        return $this->read('distinct', new Rows($query, $at, $column));
    }

    /**
     * Rows that existed at the end of the period, by the time each began.
     *
     * @param  Closure(): (\Illuminate\Database\Eloquent\Builder<*>|\Illuminate\Database\Query\Builder)  $query
     */
    public function snapshot(Closure $query, string $at, ?string $column = null, ?string $currency = null): self
    {
        return $this->read('snapshot', new Rows($query, $at, $column, $currency));
    }

    /**
     * Rows that match right now, when the app doesn't store what matched before.
     *
     * @param  Closure(): (\Illuminate\Database\Eloquent\Builder<*>|\Illuminate\Database\Query\Builder)  $query
     */
    public function currentSnapshot(Closure $query, ?string $column = null, ?string $currency = null): self
    {
        $this->currentOnly = true;

        return $this->read('snapshot', new Rows($query, null, $column, $currency));
    }

    /**
     * A metric the app can never answer. It is reported as unavailable, never as zero.
     *
     * @param  'not_applicable'|'not_tracked'|'not_exposed'  $reason
     * @param  'sum'|'distinct'|'snapshot'  $aggregation
     */
    public function unavailable(string $reason, string $message, string $aggregation): self
    {
        $this->reason = $reason;
        $this->message = $message;
        $this->aggregation = $aggregation;

        return $this;
    }

    /**
     * Reported as not_exposed while the check says no, such as a total of so few payments that it
     * is one person's. Only for a currentSnapshot(): a caller who can choose the period finds a
     * single payment by comparing two totals.
     *
     * @param  Closure(): bool  $mayShow
     */
    public function withheldUnless(Closure $mayShow, string $message): self
    {
        if (! $this->currentOnly || $this->aggregation !== 'snapshot') {
            throw new LogicException("The metric {$this->key} can only be withheld by a check when it is a currentSnapshot().");
        }

        $this->mayShow = $mayShow;
        $this->withheldMessage = $message;

        return $this;
    }

    /**
     * The first moment with complete data, YYYY-MM-DD. Periods that need earlier data get no_history.
     */
    public function availableFrom(string $time): self
    {
        $this->availableFrom = Time::parse($time, 'available_from');

        return $this;
    }

    public function aggregation(): string
    {
        return $this->aggregation ?? throw new LogicException("The metric {$this->key} doesn't say how it adds up.");
    }

    public function isCurrentOnly(): bool
    {
        return $this->currentOnly;
    }

    public function startsAt(): ?CarbonImmutable
    {
        return $this->availableFrom;
    }

    /**
     * @return list<Rows>
     */
    public function rows(): array
    {
        return $this->rows;
    }

    /**
     * @return array{status: 'unavailable', reason: string, message: string}|null
     */
    public function whyUnavailable(): ?array
    {
        return $this->reason === null
            ? null
            : ['status' => 'unavailable', 'reason' => $this->reason, 'message' => (string) $this->message];
    }

    /**
     * Asks the database, so only for when the value is read.
     *
     * @return array{status: 'unavailable', reason: string, message: string}|null
     */
    public function whyWithheld(): ?array
    {
        return $this->mayShow === null || ($this->mayShow)()
            ? null
            : ['status' => 'unavailable', 'reason' => 'not_exposed', 'message' => $this->withheldMessage];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'name' => $this->name,
            'definition' => $this->definition,
            'unit' => $this->unit,
            'aggregation' => $this->aggregation(),
            'history' => $this->currentOnly ? 'current_only' : 'full',
            'available_from' => $this->availableFrom === null ? null : Time::format($this->availableFrom),
            'status' => $this->reason === null ? 'available' : 'unavailable',
            ...$this->reason === null ? [] : ['reason' => $this->reason],
        ];
    }

    private function read(string $aggregation, Rows $rows): self
    {
        if ($this->rows !== [] && ($aggregation !== 'sum' || $this->aggregation !== 'sum')) {
            throw new LogicException("The metric {$this->key} can only read several tables as a sum.");
        }

        if ($this->unit === 'money' && $rows->column === null) {
            throw new LogicException("The metric {$this->key} needs the column that holds the amount.");
        }

        $this->aggregation = $aggregation;
        $this->rows[] = $rows;

        return $this;
    }
}
