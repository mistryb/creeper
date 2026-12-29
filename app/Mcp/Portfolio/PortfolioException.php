<?php

namespace App\Mcp\Portfolio;

use RuntimeException;

/**
 * A failed tool call, in the contract's words. Messages go to the caller, so
 * they never hold SQL, class names, record text or the names of hidden
 * fields and types.
 */
final class PortfolioException extends RuntimeException
{
    /**
     * @param  list<string>|null  $allowed
     */
    private function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly ?string $field = null,
        public readonly ?array $allowed = null,
    ) {
        parent::__construct($message);
    }

    /**
     * @param  list<string>|null  $allowed
     */
    public static function invalidInput(string $message, ?string $field = null, ?array $allowed = null): self
    {
        return new self('invalid_input', $message, $field, $allowed);
    }

    /**
     * @param  list<string>  $allowed
     */
    public static function unknownMetric(string $key, array $allowed): self
    {
        return new self('unknown_metric', "There is no metric \"{$key}\". Use one of the allowed keys.", 'metric', $allowed);
    }

    /**
     * @param  list<string>  $allowed
     */
    public static function unknownType(string $key, array $allowed): self
    {
        return new self('unknown_type', "There is no record type \"{$key}\". Use one of the allowed keys.", 'type', $allowed);
    }

    /**
     * @param  list<string>  $allowed
     */
    public static function unknownField(string $key, string $input, array $allowed): self
    {
        return new self('unknown_field', "There is no field \"{$key}\" on this record type.", $input, $allowed);
    }

    public static function notFound(): self
    {
        return new self('not_found', 'There is no such record.', 'id');
    }

    public static function internal(): self
    {
        return new self('internal_error', 'Something went wrong while answering. Try again later.');
    }

    /**
     * @return array{error: array<string, mixed>}
     */
    public function toArray(): array
    {
        return ['error' => array_filter([
            'code' => $this->errorCode,
            'message' => $this->getMessage(),
            'field' => $this->field,
            'allowed' => $this->allowed,
        ], fn (mixed $value) => $value !== null)];
    }
}
