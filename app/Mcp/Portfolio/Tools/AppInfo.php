<?php

namespace App\Mcp\Portfolio\Tools;

use App\Mcp\Portfolio\Portfolio;

/**
 * Answers from the definition alone, without querying the database.
 */
final class AppInfo extends PortfolioTool
{
    protected string $name = 'app_info';

    protected function answer(Portfolio $portfolio, array $input): array
    {
        return $portfolio->info();
    }
}
