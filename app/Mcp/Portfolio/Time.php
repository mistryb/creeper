<?php

namespace App\Mcp\Portfolio;

use Carbon\CarbonImmutable;

/**
 * Reads and writes the contract's times: UTC, to the second.
 */
final class Time
{
    public static function now(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC')->startOfSecond();
    }

    /**
     * Read YYYY-MM-DD or YYYY-MM-DDTHH:MM:SSZ. Impossible dates are refused,
     * not rolled over.
     */
    public static function parse(string $value, string $field): CarbonImmutable
    {
        $parts = [];
        $valid = preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:T(\d{2}):(\d{2}):(\d{2})Z)?$/D', $value, $parts) === 1
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
            && (int) ($parts[4] ?? 0) < 24 && (int) ($parts[5] ?? 0) < 60 && (int) ($parts[6] ?? 0) < 60;

        if (! $valid) {
            throw PortfolioException::invalidInput("\"{$field}\" must be a real UTC time: YYYY-MM-DD or YYYY-MM-DDTHH:MM:SSZ.", $field);
        }

        return CarbonImmutable::createFromFormat('!Y-m-d H:i:s', sprintf(
            '%s-%s-%s %s:%s:%s', $parts[1], $parts[2], $parts[3], $parts[4] ?? '00', $parts[5] ?? '00', $parts[6] ?? '00',
        ), 'UTC');
    }

    public static function format(\DateTimeInterface $time): string
    {
        return CarbonImmutable::instance($time)->utc()->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * How the database stores a time, for comparing with a column. Laravel
     * writes the app's local time, without a timezone.
     */
    public static function stored(CarbonImmutable $time, string $timezone): string
    {
        return $time->setTimezone($timezone)->format('Y-m-d H:i:s');
    }

    /**
     * The same for a column that holds a date without a time. A date is its midnight, so a time
     * later in the day means from the next date on.
     */
    public static function day(CarbonImmutable $time): string
    {
        return ($time->equalTo($time->startOfDay()) ? $time : $time->addDay())->format('Y-m-d');
    }
}
