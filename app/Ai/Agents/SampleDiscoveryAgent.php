<?php

namespace App\Ai\Agents;

use App\Ai\SampleSearch;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Ai\Attributes\MaxTokens;
use Laravel\Ai\Providers\Tools\WebSearch;

/**
 * Finds a visitor's competitors from their website alone.
 *
 * The same research as {@see CompetitorDiscoveryAgent} on a smaller search
 * budget, and one thing more: nobody has described this company, so it also
 * says who they are, for the digest to be written against.
 */
#[MaxTokens(8000)]
class SampleDiscoveryAgent extends CompetitorDiscoveryAgent
{
    /**
     * @return array<int, WebSearch>
     */
    public function tools(): iterable
    {
        return [
            SampleSearch::upTo((int) config('sample.discovery_searches', 3)),
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'company' => $schema->object([
                'name' => $schema->string()->max(120)->required()
                    ->description('The company whose website was given, as it calls itself.'),
                'description' => $schema->string()->max(600)->required()
                    ->description('What it sells and to whom, in one or two sentences.'),
            ])->required(),
            ...parent::schema($schema),
        ];
    }
}
