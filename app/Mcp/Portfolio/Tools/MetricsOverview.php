<?php

namespace App\Mcp\Portfolio\Tools;

use App\Mcp\Portfolio\Contract;
use App\Mcp\Portfolio\Metrics\MetricReader;
use App\Mcp\Portfolio\Metrics\Period;
use App\Mcp\Portfolio\Portfolio;
use App\Mcp\Portfolio\Time;

final class MetricsOverview extends PortfolioTool
{
    protected string $name = 'metrics_overview';

    protected function answer(Portfolio $portfolio, array $input): array
    {
        $period = Period::from($input['start'] ?? null, $input['end'] ?? null);
        $reader = new MetricReader($portfolio->timezone);
        $metrics = [];

        foreach (Contract::standardMetrics() as $standard) {
            $metrics[$standard->key] = $reader->total($portfolio->metric($standard->key), $period);
        }

        $key = $portfolio->keyMetric();

        return [
            'generated_at' => Time::format(Time::now()),
            'period' => $period->toArray(),
            'metrics' => $metrics,
            'key_metric' => ['key' => $key->key, 'result' => $metrics[$key->key] ?? $reader->total($key, $period)],
        ];
    }
}
