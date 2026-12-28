<?php

namespace Database\Factories;

use App\Enums\RunStatus;
use App\Models\SampleCreep;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/**
 * @extends Factory<SampleCreep>
 */
class SampleCreepFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $host = fake()->unique()->domainWord().'.example';

        return [
            'host' => $host,
            'url' => "https://{$host}",
            'status' => RunStatus::Queued,
        ];
    }

    public function running(): static
    {
        return $this->state(fn (): array => [
            'status' => RunStatus::Running,
            'started_at' => Carbon::now(),
        ]);
    }

    public function succeeded(): static
    {
        return $this->state(fn (): array => [
            'status' => RunStatus::Succeeded,
            'company' => 'Northwind',
            'competitors' => [
                ['subject' => 'competitor:1', 'name' => 'Acme', 'url' => 'https://acme.example', 'reason' => 'The incumbent.'],
            ],
            'report' => [
                'headline' => 'Acme cut its price.',
                'competitors' => [
                    ['subject' => 'competitor:1', 'summary' => 'A price cut.', 'items' => []],
                ],
                'notes' => null,
            ],
            'started_at' => Carbon::now()->subSeconds(42),
            'finished_at' => Carbon::now(),
        ]);
    }

    public function failed(): static
    {
        return $this->state(fn (): array => [
            'status' => RunStatus::Failed,
            'error' => 'The model provider says there is no credit left on this key.',
            'started_at' => Carbon::now()->subSeconds(5),
            'finished_at' => Carbon::now(),
        ]);
    }
}
