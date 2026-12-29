<?php

namespace App\Mcp\Portfolio\Metrics;

use App\Mcp\Portfolio\Contract;
use App\Mcp\Portfolio\PortfolioException;
use App\Mcp\Portfolio\Time;
use Carbon\CarbonImmutable;

/**
 * A stretch of UTC time: start inclusive, end exclusive.
 */
final class Period
{
    private const BUCKETS = ['day', 'week', 'month'];

    private function __construct(
        public readonly CarbonImmutable $start,
        public readonly CarbonImmutable $end,
    ) {}

    /**
     * The period asked for, or the last 30 days. An end in the future becomes now.
     */
    public static function from(?string $start, ?string $end): self
    {
        $now = Time::now();
        $end = $end === null ? $now : Time::parse($end, 'end')->min($now);
        $start = $start === null
            ? $end->subSeconds(Contract::limit('default_period_days') * 86_400)
            : Time::parse($start, 'start');

        if ($start->greaterThanOrEqualTo($end)) {
            throw PortfolioException::invalidInput('"start" must be before "end", and in the past.', 'start');
        }

        if ($end->getTimestamp() - $start->getTimestamp() > Contract::limit('max_period_days') * 86_400) {
            throw PortfolioException::invalidInput('The period can be at most '.Contract::limit('max_period_days').' days.', 'start');
        }

        return new self($start, $end);
    }

    /**
     * Every calendar bucket the period touches, oldest first. `from` and `to`
     * are the part of the bucket inside the period.
     *
     * @return non-empty-list<array{start: CarbonImmutable, from: CarbonImmutable, to: CarbonImmutable, partial: bool}>
     */
    public function buckets(string $size): array
    {
        $buckets = $this->split($size);

        if ($buckets !== null) {
            return $buckets;
        }

        foreach (self::BUCKETS as $larger) {
            if ($this->split($larger) !== null) {
                throw PortfolioException::invalidInput(
                    'That is more than '.Contract::limit('max_buckets')." buckets. Use \"{$larger}\" or a shorter period.", 'bucket',
                );
            }
        }

        throw PortfolioException::invalidInput('That is too many buckets. Use a shorter period.', 'bucket');
    }

    /**
     * @return array{start: string, end: string}
     */
    public function toArray(): array
    {
        return ['start' => Time::format($this->start), 'end' => Time::format($this->end)];
    }

    /**
     * @return non-empty-list<array{start: CarbonImmutable, from: CarbonImmutable, to: CarbonImmutable, partial: bool}>|null
     *                                                                                                                       Null when there would be too many.
     */
    private function split(string $size): ?array
    {
        $start = match ($size) {
            'day' => $this->start->startOfDay(),
            'week' => $this->start->startOfWeek(CarbonImmutable::MONDAY),
            default => $this->start->startOfMonth(),
        };
        $buckets = [];

        do {
            if (count($buckets) === Contract::limit('max_buckets')) {
                return null;
            }

            $next = match ($size) {
                'day' => $start->addDay(),
                'week' => $start->addWeek(),
                default => $start->addMonth(),
            };
            $buckets[] = [
                'start' => $start,
                'from' => $start->max($this->start),
                'to' => $next->min($this->end),
                'partial' => $start->lessThan($this->start) || $next->greaterThan($this->end),
            ];
            $start = $next;
        } while ($start->lessThan($this->end));

        return $buckets;
    }
}
