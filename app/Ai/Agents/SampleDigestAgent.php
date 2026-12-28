<?php

namespace App\Ai\Agents;

use App\Ai\SampleSearch;
use Laravel\Ai\Attributes\MaxTokens;
use Laravel\Ai\Providers\Tools\WebSearch;

/**
 * Writes the digest a visitor sees on the landing page.
 *
 * The same digest as {@see DigestAgent}, for one day and on a smaller search
 * budget. Most companies do nothing newsworthy on most days, and a page of
 * "nothing happened" shows nobody what a digest is, so a quiet competitor
 * gets its latest news instead, always under its real date.
 */
#[MaxTokens(16000)]
class SampleDigestAgent extends DigestAgent
{
    public function instructions(): string
    {
        return parent::instructions()."\n\n".<<<'PROMPT'
        This digest covers a single day and is the first one this reader has
        seen. When a competitor did nothing in the period, say in its summary
        that the day was quiet, then give the one or two most recent things
        it did in the last 90 days, each with its real date. Leave out
        anything older than that, and anything you cannot date. Never
        describe older news as if it happened in the period, in the headline
        least of all.

        You have few searches. Spend one on each competitor before you spend
        a second on any of them.
        PROMPT;
    }

    /**
     * @return array<int, WebSearch>
     */
    public function tools(): iterable
    {
        return [
            SampleSearch::upTo((int) config('sample.digest_searches', 6)),
        ];
    }
}
