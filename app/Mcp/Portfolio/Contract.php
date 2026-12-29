<?php

namespace App\Mcp\Portfolio;

use RuntimeException;
use stdClass;

/**
 * The portfolio MCP contract, read from contract.v1.schema.json. That file
 * is a copy of the shared one and is never edited here: tool
 * names, descriptions, input schemas and limits all come from it, so the
 * server can't drift from the contract.
 */
final class Contract
{
    private static ?stdClass $file = null;

    public static function path(): string
    {
        return __DIR__.'/contract.v1.schema.json';
    }

    public static function version(): string
    {
        return self::file()->contract_version;
    }

    public static function limit(string $name): int
    {
        return self::file()->limits->{$name} ?? throw new RuntimeException("The contract has no limit called {$name}.");
    }

    /**
     * One tool's name, title, description, annotations and inputSchema.
     */
    public static function tool(string $name): stdClass
    {
        foreach (self::file()->tools as $tool) {
            if ($tool->name === $name) {
                return $tool;
            }
        }

        throw new RuntimeException("The contract has no tool called {$name}.");
    }

    /**
     * The metrics every app reports, available or not.
     *
     * @return list<stdClass>
     */
    public static function standardMetrics(): array
    {
        return self::file()->standard_metrics;
    }

    private static function file(): stdClass
    {
        return self::$file ??= json_decode((string) file_get_contents(self::path()), flags: JSON_THROW_ON_ERROR);
    }
}
