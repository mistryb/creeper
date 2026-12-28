<?php

namespace App\Jobs;

use App\Actions\BuildSampleCreep;
use App\Models\SampleCreep;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Runs one visitor's sample creep, once.
 *
 * One try only: the visitor is watching and can ask again, and a silent retry
 * would pay for the research twice.
 */
class RunSampleCreep implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /**
     * Seconds after which a run nobody has heard from is taken for dead.
     * Longer than a wait for a worker and the run itself put together.
     */
    public const GIVEN_UP_AFTER = 600;

    public int $tries = 1;

    /**
     * Comfortably more than two model calls and the website fetch.
     * `retry_after` in config/queue.php must stay above this, or a slow run
     * is handed to a second worker and paid for twice.
     */
    public int $timeout = 300;

    public int $uniqueFor = self::GIVEN_UP_AFTER;

    public function __construct(public SampleCreep $creep)
    {
        $this->onQueue(config('sample.queue'));
    }

    public function uniqueId(): string
    {
        return $this->creep->id;
    }

    public function handle(BuildSampleCreep $build): void
    {
        $build->handle($this->creep);

        if ($this->creep->error !== null) {
            Log::warning('Sample creep failed.', [
                'sample_creep_id' => $this->creep->id,
                'error' => $this->creep->error,
            ]);
        }
    }

    /**
     * Anything the action did not turn into a sentence of its own — a dropped
     * connection, a timeout — still has to leave the run finished, or the
     * page would show it running forever.
     */
    public function failed(?Throwable $exception): void
    {
        $creep = $this->creep->fresh();

        if ($creep instanceof SampleCreep && ! $creep->status->isFinished()) {
            $creep->fail('The run stopped unexpectedly.');
        }

        Log::warning('Sample creep failed.', [
            'sample_creep_id' => $this->creep->id,
            'error' => $exception?->getMessage(),
        ]);
    }
}
