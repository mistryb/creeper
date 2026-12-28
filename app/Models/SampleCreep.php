<?php

namespace App\Models;

use App\Actions\BuildSampleCreep;
use App\Concerns\TracksRunStatus;
use App\Enums\RunStatus;
use App\Jobs\RunSampleCreep;
use Database\Factories\SampleCreepFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One creep run for a visitor from the landing page: a website in, and its
 * competitors and a digest of their day out. It belongs to no account, and
 * everything it found lives on the row. See {@see BuildSampleCreep}.
 *
 * @phpstan-import-type Section from Digest
 *
 * @phpstan-type Rival array{subject: string, name: string, url: string|null, reason: string}
 *
 * @property string $id
 * @property string $host The website without its `www.`, which is what makes two requests the same.
 * @property string $url
 * @property RunStatus $status
 * @property string|null $company What the company calls itself, once the model has worked it out.
 * @property list<Rival>|null $competitors Null until they have been looked for.
 * @property array{headline: string, competitors: list<Section>, notes: string|null}|null $report
 * @property string|null $provider
 * @property string|null $model
 * @property int|null $prompt_tokens
 * @property int|null $completion_tokens
 * @property string|null $error Written for whoever runs the install, not for the visitor.
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, SampleCreepRequest> $requests
 */
class SampleCreep extends Model
{
    /** @use HasFactory<SampleCreepFactory> */
    use HasFactory, HasUuids, TracksRunStatus;

    /**
     * Nothing here is mass assignable: every column is written by the run
     * itself, never from a request.
     *
     * @var list<string>
     */
    protected $guarded = ['*'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => RunStatus::class,
            'competitors' => 'array',
            'report' => 'array',
            'prompt_tokens' => 'integer',
            'completion_tokens' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /** @return HasMany<SampleCreepRequest, $this> */
    public function requests(): HasMany
    {
        return $this->hasMany(SampleCreepRequest::class);
    }

    /**
     * Runs from the last 24 hours, which is the window every limit counts in.
     *
     * @param  Builder<static>  $query
     */
    public function scopeToday(Builder $query): void
    {
        $query->where('created_at', '>', Carbon::now()->subDay());
    }

    /**
     * Runs a worker could still be working on. One whose worker died without
     * a word stays Queued or Running for good, so age settles it.
     *
     * @param  Builder<static>  $query
     */
    public function scopeUnderway(Builder $query): void
    {
        $query
            ->whereIn('status', [RunStatus::Queued, RunStatus::Running])
            ->where('created_at', '>', Carbon::now()->subSeconds(RunSampleCreep::GIVEN_UP_AFTER));
    }

    /**
     * Whether nobody is coming back to this one: it has not finished and is
     * too old to be underway.
     */
    public function isAbandoned(): bool
    {
        return ! $this->status->isFinished()
            && (bool) $this->created_at?->isBefore(Carbon::now()->subSeconds(RunSampleCreep::GIVEN_UP_AFTER));
    }

    /**
     * How long the run itself took, not counting any wait for a worker.
     */
    public function seconds(): ?int
    {
        return $this->started_at === null || $this->finished_at === null
            ? null
            : (int) round($this->started_at->diffInSeconds($this->finished_at, true));
    }

    /**
     * How long the visitor waited: the run, and the queue in front of it.
     */
    public function waited(): ?int
    {
        return $this->created_at === null || $this->finished_at === null
            ? null
            : (int) round($this->created_at->diffInSeconds($this->finished_at, true));
    }
}
