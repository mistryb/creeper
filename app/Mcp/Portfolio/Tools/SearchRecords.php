<?php

namespace App\Mcp\Portfolio\Tools;

use App\Mcp\Portfolio\Portfolio;
use App\Mcp\Portfolio\Records\RecordReader;

final class SearchRecords extends PortfolioTool
{
    protected string $name = 'search_records';

    protected function answer(Portfolio $portfolio, array $input): array
    {
        $type = $portfolio->recordType($input['type']);

        return ['type' => $type->key, ...(new RecordReader($portfolio->timezone))->search(
            $type, $input['query'] ?? null, $input['filters'] ?? [], $input['sort'] ?? null, $input['limit'], $input['cursor'] ?? null,
        )];
    }
}
