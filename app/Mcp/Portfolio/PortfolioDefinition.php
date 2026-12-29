<?php

namespace App\Mcp\Portfolio;

use App\Mcp\Portfolio\Metrics\Metric;
use App\Mcp\Portfolio\Records\RecordType;

/**
 * What one app shows on its portfolio MCP server. This is the only part an
 * app writes itself. Nothing is exposed unless it is listed here. Queries go
 * in closures, so app_info can answer without touching the database.
 */
abstract class PortfolioDefinition
{
    /**
     * @return array{key: string, name: string, url: string, description: string}
     */
    abstract public function app(): array;

    /**
     * The four shared metrics (users_total, users_new, users_active,
     * revenue), available or not, and then the app's own.
     *
     * @return list<Metric>
     */
    abstract public function metrics(): array;

    /**
     * The key of the metric that best says whether the app is doing its job.
     */
    abstract public function keyMetric(): string;

    /**
     * @return list<RecordType>
     */
    public function recordTypes(): array
    {
        return [];
    }

    /**
     * The timezone the database stores times in. Laravel writes them in the
     * app's timezone.
     */
    public function timezone(): string
    {
        return config('app.timezone') ?: 'UTC';
    }
}
