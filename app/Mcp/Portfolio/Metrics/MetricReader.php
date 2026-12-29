<?php

namespace App\Mcp\Portfolio\Metrics;

use App\Mcp\Portfolio\Contract;
use App\Mcp\Portfolio\Sql;
use App\Mcp\Portfolio\Time;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Throwable;

/**
 * Works out metric values for a period, whole or in calendar buckets.
 *
 * Buckets are cut by comparing the time column with boundaries worked out in
 * PHP, never with SQL date functions. So Postgres, MySQL and SQLite give the
 * same UTC buckets, whatever timezone the database or the app is in, and the
 * buckets of a sum always hold exactly the rows of its total.
 */
final class MetricReader
{
    public function __construct(private readonly string $timezone) {}

    /**
     * The metric for the whole period, in the contract's result shape.
     *
     * @return array<string, mixed>
     */
    public function total(Metric $metric, Period $period): array
    {
        return $this->whyNot($metric, $period, $period->end)
            ?? $this->attempt(fn () => $metric->whyWithheld() ?? $this->result($metric, $this->values($metric, [['from' => $period->start, 'to' => $period->end]])[0]));
    }

    /**
     * The metric for the whole period, and one point per bucket. When only the current state is stored there are no points.
     *
     * @return array{result: array<string, mixed>, points: list<array<string, mixed>>}
     */
    public function series(Metric $metric, Period $period, string $size): array
    {
        $buckets = $period->buckets($size);

        if ($metric->isCurrentOnly()) {
            return ['result' => $this->total($metric, $period), 'points' => []];
        }

        $whyNot = $this->whyNot($metric, $period, $buckets[0]['to']);

        if ($whyNot !== null) {
            return ['result' => $whyNot, 'points' => []];
        }

        $points = [];
        $result = $this->attempt(function () use ($metric, $period, $buckets, &$points) {
            $total = $this->total($metric, $period);

            if ($total['status'] === 'available') {
                foreach ($this->values($metric, $buckets) as $index => $value) {
                    $points[] = [
                        'start' => Time::format($buckets[$index]['start']),
                        'partial' => $buckets[$index]['partial'],
                        ...array_diff_key($this->result($metric, $value), ['status' => 0, 'unit' => 0]),
                    ];
                }
            }

            return $total;
        });

        return ['result' => $result, 'points' => $result['status'] === 'available' ? $points : []];
    }

    /**
     * @param  CarbonImmutable  $firstState  The earliest moment a snapshot has to be known for.
     * @return array<string, mixed>|null
     */
    private function whyNot(Metric $metric, Period $period, CarbonImmutable $firstState): ?array
    {
        if ($metric->whyUnavailable() !== null) {
            return $metric->whyUnavailable();
        }

        $past = $period->end->lessThan(Time::now()->subSeconds(Contract::limit('current_only_tolerance_seconds')));

        if ($metric->isCurrentOnly() && $past) {
            return $this->noHistory('Only the current state is stored, so this can only be answered for a period that ends now.');
        }

        $needs = $metric->aggregation() === 'snapshot' ? $firstState : $period->start;

        if ($metric->startsAt() !== null && $needs->lessThan($metric->startsAt())) {
            return $this->noHistory('Complete data starts at '.Time::format($metric->startsAt()).'.');
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function noHistory(string $message): array
    {
        return ['status' => 'unavailable', 'reason' => 'no_history', 'message' => $message];
    }

    /**
     * One failing source must not take the other metrics down with it.
     *
     * @param  callable(): array<string, mixed>  $read
     * @return array<string, mixed>
     */
    private function attempt(callable $read): array
    {
        try {
            return $read();
        } catch (Throwable $e) {
            report($e);

            return ['status' => 'unavailable', 'reason' => 'temporarily_unavailable', 'message' => 'This could not be read just now. Try again later.'];
        }
    }

    /**
     * @param  int|array<string, int>  $value
     * @return array<string, mixed>
     */
    private function result(Metric $metric, int|array $value): array
    {
        if (is_int($value)) {
            return ['status' => 'available', 'unit' => 'count', 'value' => $value];
        }

        return ['status' => 'available', 'unit' => 'money', 'amounts' => array_map(
            fn (string $currency, int $amount) => ['currency' => $currency, 'amount_minor' => $amount],
            array_keys($value), $value,
        )];
    }

    /**
     * One value per bucket: a count, or an amount in minor units for every
     * currency the app has ever taken.
     *
     * @param  non-empty-list<array{from: CarbonImmutable, to: CarbonImmutable}>  $buckets
     * @return list<int|array<string, int>>
     */
    private function values(Metric $metric, array $buckets): array
    {
        $snapshot = $metric->aggregation() === 'snapshot';
        $stored = $this->stored($metric, $buckets);

        if ($metric->unit === 'count') {
            $counts = array_map(fn (array $byCurrency) => (int) array_sum($byCurrency), $stored);

            return $snapshot ? $this->runningTotals($counts) : $counts;
        }

        $values = array_fill(0, count($buckets), []);

        foreach ($this->currencies($metric) as $currency) {
            $perMinorUnit = $metric->storedPerMinorUnit($currency);
            $running = $this->runningTotals(array_map(fn (array $byCurrency) => $byCurrency[$currency] ?? 0, $stored));
            $before = 0;

            foreach ($running as $index => $amount) {
                // Round the running total, not each bucket, so rounded buckets still add up to the rounded total.
                $rounded = (int) round($amount / $perMinorUnit);
                $values[$index][$currency] = $snapshot ? $rounded : $rounded - $before;
                $before = $rounded;
            }
        }

        return $values;
    }

    /**
     * What the database holds for each bucket, by currency, not yet rounded.
     *
     * @param  non-empty-list<array{from: CarbonImmutable, to: CarbonImmutable}>  $buckets
     * @return list<array<string, int|float>>
     */
    private function stored(Metric $metric, array $buckets): array
    {
        $values = array_fill(0, count($buckets), []);

        foreach ($metric->rows() as $rows) {
            $stored = fn (CarbonImmutable $time) => $rows->onDate ? Time::day($time) : Time::stored($time, $this->timezone);
            $inner = array_map(fn (array $bucket) => $stored($bucket['from']), array_slice($buckets, 1));
            $query = $this->query($rows);
            $wrap = $query->getGrammar()->wrap(...);

            // A snapshot counts everything that began before the end, however long ago.
            if ($rows->at !== null && $metric->aggregation() !== 'snapshot') {
                $query->where($rows->at, '>=', $stored($buckets[0]['from']));
            }

            // Someone whose only stored visit is after `end` may well have been here before it too, so
            // the latest visit is taken as is. `end` is at most five minutes ago.
            if ($rows->at !== null && ! $metric->isCurrentOnly()) {
                $query->where($rows->at, '<', $stored($buckets[count($buckets) - 1]['to']));
            }

            $bindings = [];
            $bucket = $rows->at === null ? '0' : $this->bucketSql($wrap($rows->at), $inner, 0, count($inner), $bindings);
            $value = match (true) {
                $rows->column === null => 'count(*)',
                $metric->aggregation() === 'distinct' => "count(distinct {$wrap($rows->column)})",
                default => "sum({$wrap($rows->column)})",
            };

            $query->addSelect(new Sql("{$bucket} as portfolio_bucket"), new Sql("{$value} as portfolio_value"))
                ->addBinding($bindings, 'select')
                ->groupBy('portfolio_bucket');

            if ($rows->currency !== null) {
                $query->addSelect("{$rows->currency} as portfolio_currency")->groupBy('portfolio_currency');
            }

            foreach ($query->get() as $row) {
                $currency = $this->currency($row->portfolio_currency ?? null, $metric);
                $values[(int) $row->portfolio_bucket][$currency] = ($values[(int) $row->portfolio_bucket][$currency] ?? 0)
                    + ($row->portfolio_value ?? 0) * $rows->sign;
            }
        }

        return $values;
    }

    /**
     * SQL for the number of the bucket a time falls in, as nested CASEs that
     * halve the boundaries each step: 400 buckets take 9 comparisons a row.
     *
     * @param  list<string>  $boundaries  Where bucket 1, 2, 3... begin.
     * @param  list<string>  $bindings
     */
    private function bucketSql(string $column, array $boundaries, int $first, int $last, array &$bindings): string
    {
        if ($first === $last) {
            return (string) $first;
        }

        $middle = intdiv($first + $last + 1, 2);
        $bindings[] = $boundaries[$middle - 1];

        return "case when {$column} < ? then ".$this->bucketSql($column, $boundaries, $first, $middle - 1, $bindings)
            .' else '.$this->bucketSql($column, $boundaries, $middle, $last, $bindings).' end';
    }

    /**
     * @return list<string>
     */
    private function currencies(Metric $metric): array
    {
        $currencies = [];

        foreach ($metric->rows() as $rows) {
            if ($rows->currency === null) {
                $currencies[] = $metric->currency();

                continue;
            }

            foreach ($this->query($rows)->distinct()->pluck($rows->currency) as $currency) {
                $currencies[] = $this->currency($currency, $metric);
            }
        }

        $currencies = array_values(array_unique($currencies ?: [$metric->currency()]));
        sort($currencies);

        return $currencies;
    }

    private function currency(mixed $stored, Metric $metric): string
    {
        $code = strtoupper(trim((string) $stored));

        return $code === '' ? $metric->currency() : $code;
    }

    /**
     * @param  list<int|float>  $values
     * @return ($values is list<int> ? list<int> : list<int|float>)
     */
    private function runningTotals(array $values): array
    {
        $total = 0;

        return array_map(function (int|float $value) use (&$total) {
            return $total += $value;
        }, $values);
    }

    /**
     * A fresh query with the app's conditions and joins, but not its columns or order.
     */
    private function query(Rows $rows): Builder
    {
        $query = ($rows->query)();
        $query = $query instanceof EloquentBuilder ? $query->toBase() : $query;
        $query->columns = null;
        // Those of a withCount() or a subquery in the select, which just went.
        $query->bindings['select'] = [];

        return $query->reorder();
    }
}
