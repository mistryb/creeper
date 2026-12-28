<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One time somebody asked for a sample creep, whether or not it had to be run.
 *
 * @property int $id
 * @property string $sample_creep_id
 * @property string $host
 * @property string $visitor A keyed hash of the visitor's address.
 * @property bool $fresh Whether this request started the run.
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read SampleCreep $sampleCreep
 */
class SampleCreepRequest extends Model
{
    /** @var list<string> */
    protected $guarded = ['*'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['fresh' => 'boolean'];
    }

    /** @return BelongsTo<SampleCreep, $this> */
    public function sampleCreep(): BelongsTo
    {
        return $this->belongsTo(SampleCreep::class);
    }
}
