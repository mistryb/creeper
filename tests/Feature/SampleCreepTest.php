<?php

use App\Actions\BuildSampleCreep;
use App\Actions\StartSampleCreep;
use App\Ai\Agents\SampleDigestAgent;
use App\Ai\Agents\SampleDiscoveryAgent;
use App\Enums\CreepProvider;
use App\Enums\RunStatus;
use App\Fetching\DomainLookup;
use App\Jobs\RunSampleCreep;
use App\Models\ApiKey;
use App\Models\Business;
use App\Models\Competitor;
use App\Models\SampleCreep;
use App\Models\SampleCreepRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Ai\Exceptions\InsufficientCreditsException;
use Laravel\Ai\Prompts\AgentPrompt;

beforeEach(function () {
    config(['marketing.enabled' => true]);

    // Nothing here may depend on what DNS says about a made-up website.
    $this->mock(DomainLookup::class)
        ->shouldReceive('exists')
        ->andReturnUsing(fn (string $host): bool => ! str_contains($host, 'missing'))
        ->byDefault();
});

/**
 * What the model makes of a visitor's website.
 */
function sampleDiscovery(?array $competitors = null): array
{
    return [
        'company' => ['name' => 'Northwind', 'description' => 'Sells analytics to small teams.'],
        'competitors' => $competitors ?? [
            ['name' => 'Acme', 'url' => 'https://acme.example', 'reason' => 'The incumbent.'],
            ['name' => 'Widgets', 'url' => 'https://widgets.example', 'reason' => 'A newer rival.'],
        ],
        'notes' => null,
    ];
}

function sampleReport(): array
{
    return [
        'headline' => 'Acme cut its price.',
        'competitors' => [
            ['subject' => 'competitor:1', 'summary' => 'A price cut.', 'items' => [
                ['title' => 'Pro is now $39', 'detail' => 'Down from $49.', 'url' => 'https://acme.example/pricing', 'date' => '2026-12-26'],
            ]],
        ],
        'notes' => null,
    ];
}

function ask(string $website = 'northwind.example', string $ip = '203.0.113.7')
{
    return test()
        ->withServerVariables(['REMOTE_ADDR' => $ip])
        ->postJson(route('sample-creeps.store'), ['website' => $website]);
}

function buildSample(?SampleCreep $creep = null): SampleCreep
{
    Http::fake(['*' => Http::response('', 404)]);

    $creep ??= SampleCreep::factory()->create(['host' => 'northwind.example', 'url' => 'https://northwind.example']);

    app(BuildSampleCreep::class)->handle($creep);

    return $creep->fresh();
}

describe('asking for one', function () {
    beforeEach(function () {
        Queue::fake();
        paySampleCreeps();
    });

    it('starts a creep of the website', function () {
        ask()
            ->assertCreated()
            ->assertJsonPath('creep.website', 'northwind.example')
            ->assertJsonPath('creep.status', 'queued')
            ->assertJsonPath('fresh', true)
            ->assertJsonPath('website_requests', 1)
            ->assertJsonPath('visitor_requests', 1);

        Queue::assertPushed(RunSampleCreep::class, 1);
    });

    it('keeps only the address of the site, however it was typed', function (string $typed, string $url, string $host) {
        ask($typed)->assertCreated();

        expect(SampleCreep::sole())->url->toBe($url)->host->toBe($host);
    })->with([
        'bare' => ['Northwind.example', 'https://northwind.example', 'northwind.example'],
        'with www' => ['www.northwind.example', 'https://www.northwind.example', 'northwind.example'],
        'plain http' => ['http://northwind.example', 'http://northwind.example', 'northwind.example'],
        'a private link' => [' https://app.northwind.example:8443/reset?token=secret#x ', 'https://app.northwind.example', 'app.northwind.example'],
    ]);

    it('refuses what is not a website, before spending anything', function (?string $typed) {
        $this->postJson(route('sample-creeps.store'), ['website' => $typed])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('website');

        expect(SampleCreep::count())->toBe(0);
        Queue::assertNothingPushed();
    })->with([
        'nothing' => [null],
        'a word' => ['northwind'],
        'a sentence' => ['my company sells hats'],
        'localhost' => ['http://localhost:8000'],
        'a private address' => ['http://192.168.1.10'],
        'any address' => ['http://203.0.113.9'],
        'another scheme' => ['ftp://northwind.example'],
        'a domain nobody has' => ['missing.example'],
    ]);

    it('is not there unless an account with a key is paying', function () {
        config(['sample.key_owner' => 'nobody@example.com']);

        ask()->assertNotFound();
    });

    it('is not there on an install with no public face', function () {
        config(['marketing.enabled' => false]);

        ask()->assertNotFound();
        $this->getJson(route('sample-creeps.show', SampleCreep::factory()->create()))->assertNotFound();
    });
});

describe('limits', function () {
    beforeEach(function () {
        Queue::fake();
        paySampleCreeps();
        config(['sample.limits' => ['per_visitor' => 2, 'per_day' => 10, 'at_once' => 10]]);
    });

    it('shows a website already creeped today again, for free', function () {
        SampleCreep::factory()->succeeded()->create(['host' => 'northwind.example']);

        ask('www.northwind.example')
            ->assertOk()
            ->assertJsonPath('fresh', false)
            ->assertJsonPath('creep.report.headline', 'Acme cut its price.');

        Queue::assertNothingPushed();
    });

    it('joins a creep somebody else is already waiting for', function () {
        $running = SampleCreep::factory()->running()->create(['host' => 'northwind.example']);

        ask()->assertOk()->assertJsonPath('creep.id', $running->id);

        Queue::assertNothingPushed();
    });

    it('runs a website again when the last one failed, was abandoned or is a day old', function (Closure $earlier) {
        $earlier();

        ask()->assertCreated();
    })->with([
        'failed' => [fn () => SampleCreep::factory()->failed()->create(['host' => 'northwind.example'])],
        'abandoned' => [fn () => SampleCreep::factory()->running()->create(['host' => 'northwind.example', 'created_at' => now()->subMinutes(11)])],
        'yesterday' => [fn () => SampleCreep::factory()->succeeded()->create(['host' => 'northwind.example', 'created_at' => now()->subHours(25)])],
    ]);

    it('counts how often a website and a visitor come back', function () {
        ask('northwind.example', '203.0.113.7');
        ask('northwind.example', '203.0.113.8');

        ask('northwind.example', '203.0.113.7')
            ->assertJsonPath('fresh', false)
            ->assertJsonPath('website_requests', 3)
            ->assertJsonPath('visitor_requests', 2);
    });

    it('gives each visitor a share, and gives it back the next day', function () {
        ask('one.example')->assertCreated();
        ask('two.example')->assertCreated();

        ask('three.example')
            ->assertTooManyRequests()
            ->assertJsonPath('limit', 'visitor')
            ->assertJsonPath('website', 'three.example');

        // Seeing one again costs nothing, so it is never refused.
        ask('one.example')->assertOk();

        // And nobody else is affected.
        ask('three.example', '203.0.113.8')->assertCreated();

        $this->travel(25)->hours();
        ask('four.example')->assertCreated();
    });

    it('stops at the daily ceiling whoever is asking', function () {
        config(['sample.limits.per_day' => 3]);
        SampleCreep::factory()->failed()->count(3)->create();

        ask()->assertTooManyRequests()->assertJsonPath('limit', 'day');
        Queue::assertNothingPushed();
    });

    it('only runs so many at the same time', function () {
        config(['sample.limits.at_once' => 1]);
        $running = SampleCreep::factory()->running()->create();

        ask()->assertTooManyRequests()->assertJsonPath('limit', 'busy');

        $running->fail('Done.');
        ask()->assertCreated();
    });

    it('stops one visitor hammering the form', function () {
        SampleCreep::factory()->succeeded()->create(['host' => 'northwind.example']);

        foreach (range(1, 10) as $attempt) {
            ask()->assertOk();
        }

        ask()->assertTooManyRequests()->assertJsonMissingPath('limit');
    });

    it('takes a whole ipv6 network for one visitor, and never keeps an address', function () {
        expect(StartSampleCreep::visitor('2001:db8:1:2::1'))
            ->toBe(StartSampleCreep::visitor('2001:db8:1:2:ffff::9'))
            ->not->toBe(StartSampleCreep::visitor('2001:db8:1:3::1'));

        ask();

        expect(SampleCreepRequest::sole()->visitor)->toHaveLength(64)->not->toContain('203.0.113.7');
    });
});

describe('running one', function () {
    it('finds the competitors and writes the digest', function () {
        paySampleCreeps();
        SampleDiscoveryAgent::fake([sampleDiscovery()]);
        SampleDigestAgent::fake([sampleReport()]);

        $creep = buildSample();

        expect($creep->status)->toBe(RunStatus::Succeeded)
            ->and($creep->company)->toBe('Northwind')
            ->and(array_column($creep->competitors, 'name'))->toBe(['Acme', 'Widgets'])
            ->and($creep->report['headline'])->toBe('Acme cut its price.')
            ->and($creep->report['competitors'])->toHaveCount(2)
            ->and($creep->report['competitors'][0]['items'][0]['url'])->toBe('https://acme.example/pricing')
            ->and($creep->seconds())->toBeInt();

        // None of it belongs to an account.
        expect(Business::count())->toBe(0)->and(Competitor::count())->toBe(0);
    });

    it('uses the cheap model it is told to, and asks about the last day', function () {
        paySampleCreeps();
        SampleDiscoveryAgent::fake([sampleDiscovery()]);
        SampleDigestAgent::fake([sampleReport()]);

        expect(buildSample()->model)->toBe('anthropic/claude-haiku-5.5');

        SampleDiscoveryAgent::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->model === 'anthropic/claude-haiku-5.5'
            && $prompt->contains('https://northwind.example')
            && $prompt->contains('No website could be read'));

        SampleDigestAgent::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->model === 'anthropic/claude-haiku-5.5'
            && $prompt->contains('Sells analytics to small teams.')
            && $prompt->contains('subject: competitor:2')
            && $prompt->contains('From '.now()->subDay()->toFormattedDateString()));
    });

    it('caps the searches each half may make', function () {
        config(['sample.discovery_searches' => 2, 'sample.digest_searches' => 5]);

        expect([...(new SampleDiscoveryAgent)->tools()][0]->maxSearches)->toBe(2)
            ->and([...(new SampleDigestAgent)->tools()][0]->maxSearches)->toBe(5);
    });

    it('spends the owner\'s newest key for the provider, only for the length of the call', function () {
        $owner = paySampleCreeps()->user;
        $newest = ApiKey::factory()->for($owner)->provider(CreepProvider::OpenRouter)->value('sk-or-v1-sample-secret-wxyz')->create();
        ApiKey::factory()->for($owner)->provider(CreepProvider::OpenAi)->create();

        $during = null;
        SampleDiscoveryAgent::fake(function () use ($newest, &$during): array {
            $during = config("ai.providers.creep_key_{$newest->id}.key");

            return sampleDiscovery();
        });
        SampleDigestAgent::fake([sampleReport()]);

        buildSample();

        expect($during)->toBe('sk-or-v1-sample-secret-wxyz')
            ->and(config("ai.providers.creep_key_{$newest->id}"))->toBeNull();
    });

    it('never lists the company itself, or more competitors than it will pay to read about', function () {
        paySampleCreeps();
        config(['sample.max_competitors' => 2]);
        SampleDiscoveryAgent::fake([sampleDiscovery([
            ['name' => 'NORTHWIND', 'url' => null, 'reason' => 'Itself, by name.'],
            ['name' => 'Someone', 'url' => 'https://www.northwind.example/about', 'reason' => 'Itself, by host.'],
            ['name' => 'One', 'url' => null, 'reason' => 'r'],
            ['name' => 'Two', 'url' => null, 'reason' => 'r'],
            ['name' => 'Three', 'url' => null, 'reason' => 'r'],
        ])]);
        SampleDigestAgent::fake([sampleReport()]);

        expect(array_column(buildSample()->competitors, 'name'))->toBe(['One', 'Two']);
    });

    it('stops before the digest when there is nobody to write about', function () {
        paySampleCreeps();
        SampleDiscoveryAgent::fake([sampleDiscovery([])]);
        SampleDigestAgent::fake([sampleReport()]);

        $creep = buildSample();

        expect($creep->status)->toBe(RunStatus::Failed);
        SampleDigestAgent::assertNeverPrompted();

        $this->getJson(route('sample-creeps.show', $creep))
            ->assertJsonPath('error', 'We could not work out who northwind.example competes with.');
    });

    it('keeps the reason for a failure from the visitor', function () {
        paySampleCreeps();
        SampleDiscoveryAgent::fake(fn () => throw new InsufficientCreditsException('Out of credit.'));

        $creep = buildSample();

        expect($creep->status)->toBe(RunStatus::Failed)
            ->and($creep->error)->toContain('no credit left');

        $this->getJson(route('sample-creeps.show', $creep))
            ->assertOk()
            ->assertJsonPath('status', 'failed')
            ->assertDontSee('credit')
            ->assertJsonMissingPath('model');
    });

    it('fails without spending anything when the key has gone', function () {
        SampleDiscoveryAgent::fake([sampleDiscovery()]);

        expect(buildSample()->status)->toBe(RunStatus::Failed);
        SampleDiscoveryAgent::assertNeverPrompted();
    });

    it('is marked failed when the job dies', function () {
        $creep = SampleCreep::factory()->running()->create();

        (new RunSampleCreep($creep))->failed(new RuntimeException('Killed.'));

        expect($creep->fresh()->status)->toBe(RunStatus::Failed);
    });

    it('tells the page a run nobody is working on is over', function () {
        $creep = SampleCreep::factory()->running()->create(['created_at' => now()->subMinutes(11)]);

        // No time either: nobody knows how long it ran, and Umami is told so.
        $this->getJson(route('sample-creeps.show', $creep))
            ->assertJsonPath('status', 'failed')
            ->assertJsonPath('seconds', null)
            ->assertJsonPath('waited', null);
    });

    it('tells the run apart from the wait for a worker', function () {
        $creep = SampleCreep::factory()->succeeded()->create(['created_at' => now()->subSeconds(60)]);

        $this->getJson(route('sample-creeps.show', $creep))
            ->assertJsonPath('seconds', 42)
            ->assertJsonPath('waited', 60);
    });

    it('leaves room for both model calls inside the job, and the job inside the queue', function () {
        $job = new RunSampleCreep(new SampleCreep);

        expect(2 * config('sample.timeout') + config('digest.fetch.fetch_timeout'))->toBeLessThan($job->timeout)
            ->and($job->timeout)->toBeLessThan(config('queue.connections.database.retry_after'));
    });
});

/*
 * What Umami can make of a creep being read. Asserted against the source
 * because the React page is never rendered by the test suite.
 */
it('sends reading milestones as text, which umami counts instead of averaging', function () {
    $hook = file_get_contents(resource_path('js/hooks/use-read-tracking.ts'));

    expect($hook)
        ->toContain('percent: String(depth)')
        ->toContain('seconds: String(seconds)');
});

it('carries reading time over a reload', function () {
    $hook = file_get_contents(resource_path('js/hooks/use-read-tracking.ts'));

    expect($hook)
        ->toContain('let seconds = recallSeconds(spent)')
        ->toContain('rememberSeconds(spent, seconds)');
});

it('gives umami no time for a run that never finished', function () {
    $form = file_get_contents(resource_path('js/components/marketing/sample-creep.tsx'));

    expect($form)
        ->toContain('...(creep.seconds === null ? {} : { seconds: creep.seconds })')
        ->toContain('...(creep.waited === null ? {} : { waited: creep.waited })');
});

it('counts the offer as seen on a screen much shorter than it', function () {
    $screen = file_get_contents(resource_path('js/components/marketing/creep-screen.tsx'));

    expect($screen)
        ->toContain("rootMargin: '0px 0px -33% 0px'")
        ->not->toContain('threshold');
});

/*
 * What a run would actually send. The agents are faked everywhere else, so
 * this is the one place a request body is looked at.
 */
it('asks openrouter for structured output with a hard cap on cheap searches', function () {
    paySampleCreeps();

    Http::fake([
        'openrouter.ai/*' => Http::sequence()
            ->push(['model' => 'anthropic/claude-haiku-5.5', 'choices' => [['message' => ['content' => json_encode(sampleDiscovery())], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 10]])
            ->push(['model' => 'anthropic/claude-haiku-5.5', 'choices' => [['message' => ['content' => json_encode(sampleReport())], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 200, 'completion_tokens' => 20]]),
        '*' => Http::response('', 404),
    ]);

    $creep = SampleCreep::factory()->create(['host' => 'northwind.example', 'url' => 'https://northwind.example']);
    app(BuildSampleCreep::class)->handle($creep);

    expect($creep->status)->toBe(RunStatus::Succeeded)
        ->and($creep->prompt_tokens)->toBe(300)
        ->and($creep->completion_tokens)->toBe(30);

    $sent = Http::recorded(fn ($request): bool => str_contains($request->url(), 'openrouter'))->map(fn ($pair) => $pair[0]->data())->values();

    expect($sent)->toHaveCount(2)
        ->and($sent->pluck('model')->unique()->all())->toBe(['anthropic/claude-haiku-5.5'])
        ->and($sent->pluck('tools')->all())->toBe([
            [['type' => 'openrouter:web_search', 'parameters' => ['max_uses' => 3, 'engine' => 'parallel', 'mode' => 'fast']]],
            [['type' => 'openrouter:web_search', 'parameters' => ['max_uses' => 6, 'engine' => 'parallel', 'mode' => 'fast']]],
        ])
        ->and($sent->pluck('max_tokens')->all())->toBe([8000, 16000])
        ->and($sent[0]['response_format']['json_schema']['schema']['required'])->toContain('company', 'competitors')
        ->and($sent[0])->not->toHaveKey('temperature');
});

it('still runs on an anthropic key, which is not told about search engines', function () {
    $owner = paySampleCreeps()->user;
    ApiKey::factory()->for($owner)->create();
    config(['sample.provider' => 'anthropic', 'sample.model' => 'claude-haiku-5-5']);

    Http::fake([
        'api.anthropic.com/*' => Http::sequence()
            ->push(['content' => [['type' => 'thinking', 'thinking' => ''], ['type' => 'text', 'text' => json_encode(sampleDiscovery())]], 'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 100, 'output_tokens' => 10]])
            ->push(['content' => [['type' => 'text', 'text' => json_encode(sampleReport())]], 'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 200, 'output_tokens' => 20]]),
        '*' => Http::response('', 404),
    ]);

    $creep = SampleCreep::factory()->create(['host' => 'northwind.example', 'url' => 'https://northwind.example']);
    app(BuildSampleCreep::class)->handle($creep);

    $sent = Http::recorded(fn ($request): bool => str_contains($request->url(), 'anthropic'))->map(fn ($pair) => $pair[0]->data())->values();

    expect($creep->status)->toBe(RunStatus::Succeeded)
        ->and($sent->pluck('tools.0.max_uses')->all())->toBe([3, 6])
        ->and($sent[0]['tools'][0])->not->toHaveKey('engine');
});
