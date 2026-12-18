<?php

return [

    /*
    | OnlyFansAPI (https://docs.onlyfansapi.com). Point FANS_API_URL at
    | http://127.0.0.1:8081/_upstream to use the local fake upstream instead.
    */
    'base_url' => env('FANS_API_URL') ?: 'https://app.onlyfansapi.com',

    'profile_path' => env('FANS_API_PROFILE_PATH', '/api/profiles/{username}'),

    /* Default API key, used by accounts that do not store their own. */
    'api_key' => env('FANS_KEY'),

    /*
    | Cached responses cost no credits but may be older; ?fresh=true always
    | asks OnlyFans and costs a credit. Both count toward the rate limit.
    */
    'fresh' => (bool) env('FANS_API_FRESH', false),

    /* Seconds. Must stay below refresh.job_timeout. */
    'timeout' => (float) env('UPSTREAM_TIMEOUT', 5),
    'connect_timeout' => (float) env('UPSTREAM_CONNECT_TIMEOUT', 2),

    /* Serves /_upstream/* from this app to simulate the upstream incident locally. */
    'fake' => [
        'enabled' => (bool) env('FAKE_UPSTREAM_ENABLED', false),
    ],
];
