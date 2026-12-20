<?php

return [

    /*
    | Which job implementation the dispatcher uses: "v2" (fixed) or "legacy"
    | (the incident reproduction). Only the workload and the regression suite flip this.
    */
    'handler' => env('REFRESH_HANDLER', 'v2'),

    'queue' => env('REFRESH_QUEUE', 'refresh'),

    /*
    | Timeout chain: services.fans.timeout < job_timeout < horizon supervisor timeout
    | < queue.connections.redis.retry_after. See README "Timeouts".
    */
    'job_timeout' => (int) env('REFRESH_JOB_TIMEOUT', 20),

    /* A refresh (all of its retries) gives up after this many seconds in the queue. */
    'retry_window' => (int) env('REFRESH_RETRY_WINDOW', 900),

    /* Upstream HTTP attempts per refresh, across rate limits / 5xx / timeouts. */
    'max_upstream_attempts' => (int) env('REFRESH_MAX_UPSTREAM_ATTEMPTS', 5),

    'backoff' => [
        'base_seconds' => (float) env('REFRESH_BACKOFF_BASE', 2),
        'cap_seconds' => (float) env('REFRESH_BACKOFF_CAP', 60),
    ],

    'rate_limit' => [
        /* Account-wide cooldown when a 429 arrives without Retry-After (full jitter). */
        'base_seconds' => (float) env('REFRESH_RATE_LIMIT_BASE', 2),
        'cap_seconds' => (float) env('REFRESH_RATE_LIMIT_CAP', 120),
        /* Cap on an upstream-supplied Retry-After so a bad header cannot park work for days. */
        'max_retry_after_seconds' => (int) env('REFRESH_MAX_RETRY_AFTER', 900),
    ],

    'schedule' => [
        /* Strictly greater than this many likes refreshes every high_interval_hours. */
        'likes_threshold' => 100000,
        'high_interval_hours' => 24,
        'low_interval_hours' => 72,
        /* After a refresh finally fails, try again sooner than the normal interval. */
        'failure_backoff_minutes' => 15,
        /* A refresh still pending after this long is considered lost and may be queued again. */
        'stuck_after_minutes' => (int) env('REFRESH_STUCK_AFTER_MINUTES', 60),
        'chunk' => 500,
    ],

    'max_response_bytes' => (int) env('REFRESH_MAX_RESPONSE_BYTES', 1_048_576),

    /*
    | Local-only fault injection used by `workload:crash` to kill a worker right
    | after the profile write and before the job is acknowledged.
    */
    'chaos_enabled' => (bool) env('REFRESH_CHAOS_ENABLED', false),
];
