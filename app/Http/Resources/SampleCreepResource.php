<?php

namespace App\Http\Resources;

use App\Enums\RunStatus;
use App\Models\SampleCreep;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A sample creep as the visitor sees it. Why one failed, what it cost and
 * which model wrote it are for whoever runs the install.
 *
 * @mixin SampleCreep
 */
class SampleCreepResource extends JsonResource
{
    /** @var string|null */
    public static $wrap = null;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        // A run whose worker died is over, whatever its row says, and the page
        // would otherwise go on asking after it.
        $status = $this->isAbandoned() ? RunStatus::Failed : $this->status;

        return [
            'id' => $this->id,
            'website' => $this->host,
            'status' => $status->value,
            'company' => $this->company,
            'competitors' => $this->competitors,
            'report' => $this->report,
            'error' => $status === RunStatus::Failed ? $this->apology() : null,
            'seconds' => $this->seconds(),
            'waited' => $this->waited(),
        ];
    }

    private function apology(): string
    {
        return $this->competitors === []
            ? "We could not work out who {$this->host} competes with."
            : 'That creep did not come together. Try it again.';
    }
}
