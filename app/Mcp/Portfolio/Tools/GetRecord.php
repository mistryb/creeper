<?php

namespace App\Mcp\Portfolio\Tools;

use App\Mcp\Portfolio\Portfolio;
use App\Mcp\Portfolio\Records\RecordReader;

final class GetRecord extends PortfolioTool
{
    protected string $name = 'get_record';

    protected function answer(Portfolio $portfolio, array $input): array
    {
        $type = $portfolio->recordType($input['type']);

        return ['type' => $type->key, 'record' => (new RecordReader($portfolio->timezone))->find($type, $input['id'])];
    }
}
