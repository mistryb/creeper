<?php

return [

    /*
    |--------------------------------------------------------------------------
    | The Key It Spends
    |--------------------------------------------------------------------------
    |
    | The landing page can run one creep for a visitor who has no account and
    | no key, so somebody else has to pay for it. Name the account that does:
    | the newest key on its keyring for `provider` is the one spent. The key
    | itself stays encrypted on the keyring and never appears here.
    |
    | Leave the owner empty and there is no sample: the landing page shows its
    | written example instead. Give that account a key of its own with a
    | monthly limit set at the provider, so this can never spend another one.
    |
    */

    'key_owner' => env('SAMPLE_KEY_OWNER'),
    'provider' => env('SAMPLE_PROVIDER', 'anthropic'),

    /*
    |--------------------------------------------------------------------------
    | The Model
    |--------------------------------------------------------------------------
    |
    | Pinned to the cheapest model that can search, rather than left to the
    | provider's default. `timeout` bounds each of the two model calls; both,
    | plus reading the homepage, have to fit inside RunSampleCreep::$timeout.
    |
    */

    'model' => env('SAMPLE_MODEL', 'claude-haiku-5-5'),
    'timeout' => (int) env('SAMPLE_TIMEOUT', 120),

    /*
    |--------------------------------------------------------------------------
    | The Cost Of One Run
    |--------------------------------------------------------------------------
    |
    | Searches cost about a cent each and are most of the bill. Anthropic and
    | OpenRouter are told these caps and hold to them; laravel/ai does not pass
    | them to OpenAI or Gemini, so changing `provider` loses the ceiling.
    |
    */

    'max_competitors' => (int) env('SAMPLE_MAX_COMPETITORS', 4),
    'discovery_searches' => (int) env('SAMPLE_DISCOVERY_SEARCHES', 3),
    'digest_searches' => (int) env('SAMPLE_DIGEST_SEARCHES', 6),

    /*
    |--------------------------------------------------------------------------
    | Limits
    |--------------------------------------------------------------------------
    |
    | All counted over the last 24 hours. A website already creeped in that
    | time is shown the same creep again, which costs nothing and counts
    | against nobody. `per_day` is the ceiling on the bill: that many runs is
    | the most that can be paid for, whoever is asking. `at_once` keeps samples
    | from filling the queue that customers' digests also wait in.
    |
    */

    'limits' => [
        'per_visitor' => (int) env('SAMPLE_PER_VISITOR', 3),
        'per_day' => (int) env('SAMPLE_PER_DAY', 50),
        'at_once' => (int) env('SAMPLE_AT_ONCE', 3),
    ],

    /*
    | The queue samples wait in. Null is the default queue, which every worker
    | already reads. To let digests always go first, name one here and run the
    | worker with `--queue=default,samples`.
    */
    'queue' => env('SAMPLE_QUEUE'),

];
