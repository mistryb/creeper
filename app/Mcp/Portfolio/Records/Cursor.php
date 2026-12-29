<?php

namespace App\Mcp\Portfolio\Records;

use App\Mcp\Portfolio\PortfolioException;

/**
 * Where the next page starts. Signed together with the rest of the search,
 * so it only works with the same arguments. It holds no search text and no
 * record values.
 */
final class Cursor
{
    /**
     * @param  array<string, mixed>  $search
     */
    public static function encode(int $offset, array $search): string
    {
        return rtrim(strtr(base64_encode($offset.'.'.self::signature($offset, $search)), '+/', '-_'), '=');
    }

    /**
     * @param  array<string, mixed>  $search
     */
    public static function decode(?string $cursor, array $search): int
    {
        if ($cursor === null) {
            return 0;
        }

        $decoded = (string) base64_decode(strtr($cursor, '-_', '+/'), true);

        if (preg_match('/^([1-9][0-9]{0,17})\.([0-9a-f]{64})$/D', $decoded, $parts) !== 1
            || ! hash_equals(self::signature((int) $parts[1], $search), $parts[2])) {
            throw PortfolioException::invalidInput('That cursor does not belong to this search. Send next_cursor from the previous page with every other argument unchanged.', 'cursor');
        }

        return (int) $parts[1];
    }

    /**
     * @param  array<string, mixed>  $search
     */
    private static function signature(int $offset, array $search): string
    {
        return hash_hmac('sha256', $offset.'|'.json_encode($search, JSON_THROW_ON_ERROR), 'portfolio-mcp-cursor|'.config('app.key'));
    }
}
