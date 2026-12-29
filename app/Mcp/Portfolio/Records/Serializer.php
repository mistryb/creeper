<?php

namespace App\Mcp\Portfolio\Records;

use App\Mcp\Portfolio\Contract;
use App\Mcp\Portfolio\Time;
use BackedEnum;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * Turns a database row into the declared fields and nothing else: typed,
 * masked, cleaned and cut to size.
 */
final class Serializer
{
    /** Room for the parts of a result around its records. */
    private const ENVELOPE_BYTES = 2_048;

    public function __construct(private readonly string $timezone) {}

    /**
     * @return array{id: string, fields: array<string, mixed>, truncated: list<string>}
     */
    public function record(RecordType $type, mixed $row, bool $detail): array
    {
        $divisor = 1;

        // A single record that is too big on its own has its long fields cut shorter until it fits.
        do {
            $record = $this->serialize($type, $row, $detail, $divisor);
            $divisor *= 2;
        } while ($this->bytes($record) > $this->room() && $divisor <= 512);

        return $record;
    }

    /**
     * The first of these records that fit in one result together. Always at least one.
     *
     * @param  list<array{id: string, fields: array<string, mixed>, truncated: list<string>}>  $records
     * @return list<array{id: string, fields: array<string, mixed>, truncated: list<string>}>
     */
    public function fit(array $records): array
    {
        $bytes = 0;

        foreach ($records as $index => $record) {
            $bytes += $this->bytes($record) + 1;

            if ($index > 0 && $bytes > $this->room()) {
                return array_slice($records, 0, $index);
            }
        }

        return $records;
    }

    private function room(): int
    {
        return Contract::limit('max_result_bytes') - self::ENVELOPE_BYTES;
    }

    /**
     * Counted with everything escaped, so it is never less than what is sent.
     *
     * @param  array<string, mixed>  $record
     */
    private function bytes(array $record): int
    {
        return strlen(json_encode($record, JSON_THROW_ON_ERROR));
    }

    /**
     * @return array{id: string, fields: array<string, mixed>, truncated: list<string>}
     */
    private function serialize(RecordType $type, mixed $row, bool $detail, int $divisor): array
    {
        $fields = [];
        $truncated = [];

        foreach ($type->fields as $key => $field) {
            if ($field->isDetailOnly() && ! $detail) {
                continue;
            }

            $cut = false;
            $fields[$key] = $this->value($field, $field->read($row), $divisor, $cut);

            if ($cut) {
                $truncated[] = $key;
            }
        }

        return ['id' => (string) data_get($row, $type->idAttribute()), 'fields' => $fields, 'truncated' => $truncated];
    }

    private function value(Field $field, mixed $raw, int $divisor, bool &$cut): mixed
    {
        if ($raw === null) {
            return null;
        }

        $string = intdiv(Contract::limit('max_string_length'), $divisor) ?: 1;

        return match ($field->type) {
            'integer' => (int) $raw,
            'number' => is_finite((float) $raw) ? (float) $raw : null,
            'boolean' => (bool) $raw,
            'date' => $raw instanceof DateTimeInterface ? $raw->format('Y-m-d') : substr((string) $raw, 0, 10),
            'datetime' => Time::format($raw instanceof DateTimeInterface ? $raw : CarbonImmutable::parse((string) $raw, $this->timezone)),
            'money' => ['currency' => strtoupper((string) $raw['currency']), 'amount_minor' => (int) $raw['amount_minor']],
            'url' => $this->url($this->clean($raw), $string, $cut),
            'list' => $this->list($raw, $string, max(1, intdiv(Contract::limit('max_list_items'), $divisor)), $cut),
            'text' => $this->string($field, $raw, intdiv(Contract::limit('max_text_length'), $divisor), $cut),
            default => $this->string($field, $raw, $string, $cut),
        };
    }

    private function string(Field $field, mixed $raw, int $length, bool &$cut): ?string
    {
        // Mask before cutting, so half an email is never left at the end.
        $value = Masker::mask($field->masking(), $this->clean($raw));

        return $value === null ? null : $this->cut($value, $length, $cut);
    }

    private function url(string $url, int $length, bool &$cut): ?string
    {
        $parts = parse_url($url);

        if ($parts === false || preg_match('~^https?://~i', $url) !== 1 || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        $secret = '/(^|[&;?])[^=&;]*(token|secret|signature|password|credential|api_?key|\bsig|\bkey|\bcode|\bauth)[^=&;]*=/i';

        if (preg_match($secret, rawurldecode($parts['query'] ?? '')) === 1 || preg_match($secret, rawurldecode($parts['fragment'] ?? '')) === 1) {
            return null;
        }

        return $this->cut($url, $length, $cut);
    }

    /**
     * @return list<string>
     */
    private function list(mixed $raw, int $length, int $items, bool &$cut): array
    {
        $values = [];

        foreach ($raw as $item) {
            if (count($values) === $items) {
                $cut = true;

                break;
            }

            $values[] = $this->cut($this->clean($item), $length, $cut);
        }

        return $values;
    }

    private function cut(string $value, int $length, bool &$cut): string
    {
        if (mb_strlen($value) <= $length) {
            return $value;
        }

        $cut = true;

        return mb_substr($value, 0, $length - 1).'…';
    }

    /**
     * Valid UTF-8 without control characters, except newline and tab.
     */
    private function clean(mixed $raw): string
    {
        $value = mb_scrub((string) ($raw instanceof BackedEnum ? $raw->value : $raw), 'UTF-8');

        return (string) preg_replace('/[^\P{Cc}\t\n]/u', '', $value);
    }
}
