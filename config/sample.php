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
    'provider' => env('SAMPLE_PROVIDER', 'openrouter'),

    /*
    |--------------------------------------------------------------------------
    | The Model
    |--------------------------------------------------------------------------
    |
    | Pinned to a small, cheap model rather than left to the provider's default,
    | and named the way the provider names it: this is OpenRouter's name for
    | it, so changing `provider` means changing this too. `timeout` bounds each of the two model calls; both,
    | plus reading the homepage, have to fit inside RunSampleCreep::$timeout.
    |
    */

    'model' => env('SAMPLE_MODEL', 'anthropic/claude-haiku-5.5'),
    'timeout' => (int) env('SAMPLE_TIMEOUT', 120),

    /*
    |--------------------------------------------------------------------------
    | The Cost Of One Run
    |--------------------------------------------------------------------------
    |
    | How many searches each half of a run may make. laravel/ai passes these
    | caps to OpenRouter and Anthropic but not to OpenAI or Gemini, so changing
    | `provider` to either of those loses the ceiling.
    |
    | OpenRouter lets us choose who does the searching, and that sets the price:
    | Parallel's `fast` mode is a tenth of a cent a search, its `basic` mode or
    | Exa about half a cent, and `native` (Anthropic's own) a cent. Engines are
    | listed at openrouter.ai/docs under server tools. Other providers ignore
    | both settings.
    |
    */

    'max_competitors' => (int) env('SAMPLE_MAX_COMPETITORS', 4),
    'discovery_searches' => (int) env('SAMPLE_DISCOVERY_SEARCHES', 3),
    'digest_searches' => (int) env('SAMPLE_DIGEST_SEARCHES', 6),
    'search' => [
        'engine' => env('SAMPLE_SEARCH_ENGINE', 'parallel'),
        'mode' => env('SAMPLE_SEARCH_MODE', 'fast'),
    ],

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
