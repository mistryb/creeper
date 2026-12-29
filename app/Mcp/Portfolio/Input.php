<?php

namespace App\Mcp\Portfolio;

use stdClass;

/**
 * Checks tool arguments against the tool's own inputSchema, so what
 * tools/list promises is exactly what is enforced. Anything the schema
 * doesn't declare is refused, never ignored. It knows only the JSON Schema
 * keywords the contract uses.
 */
final class Input
{
    /**
     * The arguments, with defaults filled in.
     *
     * @param  array<array-key, mixed>  $arguments
     * @return array<string, mixed>
     */
    public static function check(stdClass $schema, array $arguments): array
    {
        $properties = (array) $schema->properties;

        foreach (array_keys($arguments) as $name) {
            if (! array_key_exists($name, $properties)) {
                throw PortfolioException::invalidInput(
                    self::isKey($name) ? "This tool has no input \"{$name}\"." : 'This tool was given an input it does not have.',
                    self::isKey($name) ? (string) $name : null,
                    array_keys($properties),
                );
            }
        }

        foreach ($schema->required ?? [] as $name) {
            if (! array_key_exists($name, $arguments)) {
                throw PortfolioException::invalidInput("The input \"{$name}\" is required.", $name);
            }
        }

        $checked = [];

        foreach ($properties as $name => $rules) {
            if (array_key_exists($name, $arguments)) {
                $checked[$name] = self::value($name, $arguments[$name], $rules);
            } elseif (property_exists($rules, 'default')) {
                $checked[$name] = $rules->default;
            }
        }

        return $checked;
    }

    /**
     * Whether a string has the shape of a metric, record type or field key,
     * which makes it safe to repeat in a message.
     */
    public static function isKey(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $value) === 1;
    }

    /**
     * Refuse text no stored value can contain. Postgres fails on a null byte.
     */
    public static function text(string $value, string $field): string
    {
        if (preg_match('/[^\P{Cc}\t\n]/u', $value) !== 0) {
            throw PortfolioException::invalidInput("\"{$field}\" can't contain control characters.", $field);
        }

        return $value;
    }

    private static function value(string $name, mixed $value, stdClass $rules): mixed
    {
        return match ($rules->type) {
            'string' => self::string($name, $value, $rules),
            'integer' => self::integer($name, $value, $rules),
            'object' => self::object($name, $value, $rules),
            default => throw new \LogicException("Unsupported input type {$rules->type}."),
        };
    }

    private static function string(string $name, mixed $value, stdClass $rules): string
    {
        if (! is_string($value)) {
            throw PortfolioException::invalidInput("\"{$name}\" must be a string.", $name);
        }

        if (isset($rules->enum) && ! in_array($value, $rules->enum, true)) {
            throw PortfolioException::invalidInput("\"{$name}\" must be one of the allowed values.", $name, $rules->enum);
        }

        $length = mb_strlen($value);

        if ($length < ($rules->minLength ?? 0) || $length > ($rules->maxLength ?? PHP_INT_MAX)) {
            throw PortfolioException::invalidInput("\"{$name}\" must be {$rules->minLength} to {$rules->maxLength} characters long.", $name);
        }

        // The D modifier makes $ mean the very end, as it does in JSON Schema.
        if (isset($rules->pattern) && preg_match('~'.$rules->pattern.'~Du', $value) !== 1) {
            throw PortfolioException::invalidInput("\"{$name}\" is not in the right format. ".($rules->description ?? ''), $name);
        }

        return $value;
    }

    private static function integer(string $name, mixed $value, stdClass $rules): int
    {
        // JSON has one number type, so 20.0 is as whole as 20.
        $whole = is_int($value) || (is_float($value) && floor($value) === $value);

        if (! $whole || $value < $rules->minimum || $value > $rules->maximum) {
            throw PortfolioException::invalidInput("\"{$name}\" must be a whole number from {$rules->minimum} to {$rules->maximum}.", $name);
        }

        return (int) $value;
    }

    /**
     * @return array<string, mixed>
     */
    private static function object(string $name, mixed $value, stdClass $rules): array
    {
        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            throw PortfolioException::invalidInput("\"{$name}\" must be an object.", $name);
        }

        if (count($value) > $rules->maxProperties) {
            throw PortfolioException::invalidInput("\"{$name}\" can hold at most {$rules->maxProperties} fields.", $name);
        }

        foreach (array_keys($value) as $key) {
            if (! self::isKey($key)) {
                throw PortfolioException::invalidInput("\"{$name}\" has a name that is not a field key.", $name);
            }
        }

        return $value;
    }
}
