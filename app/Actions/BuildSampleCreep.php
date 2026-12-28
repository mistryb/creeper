<?php

namespace App\Actions;

use App\Ai\Agents\SampleDigestAgent;
use App\Ai\Agents\SampleDiscoveryAgent;
use App\Ai\ProviderFailure;
use App\Ai\SampleKey;
use App\Ai\UserKeyProvider;
use App\Fetching\Homepage;
use App\Fetching\PageDigest;
use App\Models\ApiKey;
use App\Models\Business;
use App\Models\Competitor;
use App\Models\SampleCreep;
use Illuminate\Support\Carbon;
use Laravel\Ai\Responses\Data\Usage;
use Laravel\Ai\Responses\StructuredAgentResponse;
use Throwable;

/**
 * Runs one sample creep to the end: reads the website, finds its competitors,
 * and writes the digest of their last day.
 *
 * This is discovery and a digest back to back, held to the same checks —
 * {@see DiscoverCompetitors::validated()} and {@see BuildDigest::normalise()}
 * — but on models that are never saved, because a visitor has no account for
 * a company to belong to.
 *
 * Every way this can go wrong ends with the run marked Failed. The reason is
 * kept for whoever runs the install; the visitor is told something kinder.
 */
class BuildSampleCreep
{
    public function __construct(
        private SampleKey $key,
        private UserKeyProvider $keys,
        private Homepage $homepage,
        private DiscoverCompetitors $discover,
        private BuildDigest $digest,
    ) {}

    public function handle(SampleCreep $creep): void
    {
        $apiKey = $this->key->find();

        if ($apiKey === null) {
            $creep->fail('There is no key to spend: check SAMPLE_KEY_OWNER and that account\'s API keys.');

            return;
        }

        $creep->markRunning();
        $creep->forceFill([
            'provider' => $apiKey->provider->value,
            'model' => config('sample.model'),
        ])->save();

        try {
            $this->run($creep, $apiKey);
        } catch (Throwable $exception) {
            $creep->fail(ProviderFailure::explain($exception, $apiKey->provider) ?? throw $exception);
        }
    }

    private function run(SampleCreep $creep, ApiKey $apiKey): void
    {
        $found = $this->keys->using($apiKey, fn (string $instance) => (new SampleDiscoveryAgent)->prompt(
            $this->discoveryPrompt($creep, $this->homepage->read($creep->url)),
            provider: $instance,
            model: config('sample.model'),
            timeout: (int) config('sample.timeout', 120),
        ));

        $this->spend($creep, $found->usage);

        $raw = $found instanceof StructuredAgentResponse ? $found->toArray() : [];
        $proposals = $this->discover->validated($raw);

        if ($proposals === null) {
            $creep->fail('The model returned something that was not a list of competitors.');

            return;
        }

        $business = $this->business($creep, $raw['company'] ?? null);
        $competitors = $this->competitors($business, $proposals['competitors']);

        // Saved before the digest is written, so the page can name them while
        // the visitor waits for the rest.
        $creep->forceFill([
            'company' => $business->name,
            'competitors' => array_map(fn (Competitor $competitor): array => [
                'subject' => $competitor->subject(),
                'name' => $competitor->name,
                'url' => $competitor->url,
                'reason' => (string) $competitor->reason,
            ], $competitors),
        ])->save();

        if ($competitors === []) {
            $creep->fail('No competitors were found for this website.');

            return;
        }

        $now = Carbon::now();

        $written = $this->keys->using($apiKey, fn (string $instance) => (new SampleDigestAgent)->prompt(
            $this->digest->prompt($business, $competitors, $now->copy()->subDay(), $now),
            provider: $instance,
            model: config('sample.model'),
            timeout: (int) config('sample.timeout', 120),
        ));

        $this->spend($creep, $written->usage);

        $report = $written instanceof StructuredAgentResponse
            ? $this->digest->normalise($written->toArray(), $competitors)
            : null;

        if ($report === null) {
            $creep->fail('The model returned a digest that was not in the expected shape.');

            return;
        }

        $creep->succeed($report);
    }

    private function discoveryPrompt(SampleCreep $creep, ?PageDigest $website): string
    {
        $most = (int) config('sample.max_competitors', 4);

        return implode("\n\n", [
            "# The company\nWebsite: {$creep->url}\nNobody has described this company. Work out who they are from the website and the web.",
            "# How many\nList {$most} competitors at most.",
            $website === null
                ? "# Website\nNo website could be read for this company."
                : "# Website digest\n".$website->toPrompt($creep->url),
        ]);
    }

    /**
     * The visitor's company, as far as the model could tell. Never saved.
     */
    private function business(SampleCreep $creep, mixed $company): Business
    {
        $said = fn (string $field, int $max): string => is_array($company) && is_string($company[$field] ?? null)
            ? mb_substr(trim($company[$field]), 0, $max)
            : '';

        return new Business([
            'name' => $said('name', 120) ?: $creep->host,
            'url' => $creep->url,
            'description' => $said('description', 1000) ?: "The company at {$creep->host}.",
        ]);
    }

    /**
     * The proposals worth writing about, numbered so the digest can refer to
     * them. Never saved.
     *
     * @param  list<array{name: string, url: string|null, reason: string}>  $proposals
     * @return list<Competitor>
     */
    private function competitors(Business $business, array $proposals): array
    {
        $rivals = array_filter($proposals, fn (array $proposal): bool => mb_strtolower($proposal['name']) !== mb_strtolower($business->name)
            && Competitor::hostOf($proposal['url']) !== $business->host());

        $rivals = array_slice(array_values($rivals), 0, max(1, (int) config('sample.max_competitors', 4)));

        return array_map(
            fn (array $rival, int $index): Competitor => (new Competitor)->forceFill([...$rival, 'id' => $index + 1]),
            $rivals,
            array_keys($rivals),
        );
    }

    /**
     * Add what a call used to the run, as soon as it is known: a run that
     * fails halfway has still been paid for.
     */
    private function spend(SampleCreep $creep, Usage $usage): void
    {
        $creep->forceFill([
            'prompt_tokens' => (int) $creep->prompt_tokens + $usage->promptTokens,
            'completion_tokens' => (int) $creep->completion_tokens + $usage->completionTokens,
        ])->save();
    }
}
