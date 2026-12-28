<?php

namespace App\Actions;

use App\Enums\RunStatus;
use App\Jobs\RunSampleCreep;
use App\Models\Competitor;
use App\Models\SampleCreep;
use App\Models\SampleCreepRequest;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;

/**
 * Decides whether a visitor's website gets a creep, and starts it.
 *
 * Everything that keeps the landing page from being an open tab on somebody's
 * API key is here. A website creeped in the last day is shown again for free;
 * anything new has to get past the visitor's share, the install's share and
 * the number being written right now, in that order. It is all done under one
 * lock, because a burst of requests that each counted before any of them
 * wrote would sail past every limit at once.
 */
class StartSampleCreep
{
    /**
     * @param  string  $visitor  See {@see visitor()}.
     *
     * @throws SampleCreepRefused
     */
    public function handle(string $url, string $visitor): SampleCreepRequest
    {
        $host = (string) Competitor::hostOf($url);

        try {
            $asked = Cache::lock('start-sample-creep', 10)->block(
                5,
                fn (): SampleCreepRequest => $this->start($url, $host, $visitor),
            );
        } catch (LockTimeoutException) {
            throw SampleCreepRefused::busy($host);
        }

        if ($asked->fresh) {
            RunSampleCreep::dispatch($asked->sampleCreep);
        }

        return $asked;
    }

    /**
     * Who is asking, as a keyed hash of where they are asking from.
     *
     * An IPv6 connection is handed a whole /64 to pick addresses from, so the
     * network is what counts there; anything narrower is no limit at all.
     */
    public static function visitor(?string $ip): string
    {
        $packed = $ip === null ? false : @inet_pton($ip);

        if ($packed !== false && strlen($packed) === 16) {
            $ip = bin2hex(substr($packed, 0, 8));
        }

        return hash_hmac('sha256', (string) $ip, (string) config('app.key'));
    }

    /**
     * @throws SampleCreepRefused
     */
    private function start(string $url, string $host, string $visitor): SampleCreepRequest
    {
        $creep = $this->existing($host);
        $fresh = $creep === null;

        if ($creep === null) {
            $this->guard($host, $visitor);

            $creep = new SampleCreep;
            $creep->forceFill(['host' => $host, 'url' => $url, 'status' => RunStatus::Queued])->save();
        }

        $request = new SampleCreepRequest;
        $request->forceFill(['host' => $host, 'visitor' => $visitor, 'fresh' => $fresh]);
        $creep->requests()->save($request);
        $request->setRelation('sampleCreep', $creep);

        return $request;
    }

    /**
     * A creep of this website from the last day that is finished or still on
     * its way. A failed one is no use to anybody, so it is run again.
     */
    private function existing(string $host): ?SampleCreep
    {
        return SampleCreep::query()
            ->today()
            ->where('host', $host)
            ->where(fn (Builder $query) => $query
                ->where('status', RunStatus::Succeeded)
                ->orWhere(fn (Builder $query) => $query->underway()))
            ->latest()
            ->first();
    }

    /**
     * @throws SampleCreepRefused
     */
    private function guard(string $host, string $visitor): void
    {
        $theirs = SampleCreepRequest::query()
            ->where('visitor', $visitor)
            ->where('fresh', true)
            ->where('created_at', '>', now()->subDay())
            ->count();

        if ($theirs >= (int) config('sample.limits.per_visitor', 3)) {
            throw SampleCreepRefused::visitor($host);
        }

        if (SampleCreep::query()->today()->count() >= (int) config('sample.limits.per_day', 50)) {
            throw SampleCreepRefused::day($host);
        }

        if (SampleCreep::query()->underway()->count() >= (int) config('sample.limits.at_once', 3)) {
            throw SampleCreepRefused::busy($host);
        }
    }
}
