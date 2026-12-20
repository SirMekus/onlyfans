<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'fans' => [
        /*
        | OnlyFansAPI (https://docs.onlyfansapi.com). Point FANS_API_URL at
        | http://127.0.0.1:8081/_upstream to use the local fake upstream instead.
        */
        'base_url' => env('FANS_API_URL') ?: 'https://api.fansapi.com',

        'profile_path' => env('FANS_API_PROFILE_PATH', '/api/profiles/{username}'),

        /*
        | Account name => API key, read only by AccountSeeder. At runtime the key
        | always comes from the accounts table; re-run the seeder after changing one.
        */
        'seed_accounts' => [
            'default' => env('FANS_KEY'),
        ],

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
    ],

];
