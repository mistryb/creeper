<?php

namespace App\Http\Controllers;

use App\Actions\StartSampleCreep;
use App\Ai\SampleKey;
use App\Http\Requests\StoreSampleCreepRequest;
use App\Http\Resources\SampleCreepResource;
use App\Models\SampleCreep;
use App\Models\SampleCreepRequest;
use Illuminate\Http\JsonResponse;

/**
 * The creep a visitor can run from the landing page, without an account.
 *
 * Whether there is one is asked per request, for the same reason as in
 * HomeController: `route:cache` would otherwise bake the decision in.
 */
class SampleCreepController extends Controller
{
    /**
     * Start a creep of a website, or hand back today's.
     *
     * Alongside it go the two counts Umami cannot work out for itself: how
     * often this website has been asked for, and how often this visitor has
     * asked.
     */
    public function store(StoreSampleCreepRequest $request, SampleKey $key, StartSampleCreep $start): JsonResponse
    {
        abort_unless($key->isAvailable(), 404);

        $asked = $start->handle($request->validated('website'), StartSampleCreep::visitor($request->ip()));

        return response()->json([
            'creep' => SampleCreepResource::make($asked->sampleCreep),
            'fresh' => $asked->fresh,
            'website_requests' => SampleCreepRequest::query()->where('host', $asked->host)->count(),
            'visitor_requests' => SampleCreepRequest::query()->where('visitor', $asked->visitor)->count(),
        ], $asked->fresh ? 201 : 200);
    }

    /**
     * How a creep is getting on. The page asks every few seconds.
     */
    public function show(SampleCreep $sampleCreep): SampleCreepResource
    {
        abort_unless(config('marketing.enabled'), 404);

        return SampleCreepResource::make($sampleCreep);
    }
}
