<?php

namespace App\Ai;

use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Providers\Tools\WebSearch;

/**
 * The web search a landing page sample is given: capped, because searches are
 * what a sample costs, and on OpenRouter run by the engine we name.
 *
 * Left alone, OpenRouter uses the search of whoever made the model, which for
 * Claude is ten times the price of the cheapest engine it offers.
 */
class SampleSearch
{
    public static function upTo(int $searches): WebSearch
    {
        $options = array_filter([
            'engine' => config('sample.search.engine'),
            'mode' => config('sample.search.mode'),
        ]);

        return (new WebSearch)
            ->max($searches)
            ->withProviderOptions(fn (Lab|string $provider): array => $provider === Lab::OpenRouter ? $options : []);
    }
}
