<?php

namespace App\Mcp\Portfolio\Tools;

use App\Mcp\Portfolio\Metrics\MetricReader;
use App\Mcp\Portfolio\Metrics\Period;
use App\Mcp\Portfolio\Portfolio;
use App\Mcp\Portfolio\Time;

final class MetricsTimeseries extends PortfolioTool
{
    protected string $name = 'metrics_timeseries';

    protected function answer(Portfolio $portfolio, array $input): array
    {
        $metric = $portfolio->metric($input['metric']);
        $period = Period::from($input['start'] ?? null, $input['end'] ?? null);

        return [
            'generated_at' => Time::format(Time::now()),
            'metric' => $metric->key,
            'bucket' => $input['bucket'],
            'period' => $period->toArray(),
            ...(new MetricReader($portfolio->timezone))->series($metric, $period, $input['bucket']),
        ];
    }
}
