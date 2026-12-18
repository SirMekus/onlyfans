<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Enabled
    |--------------------------------------------------------------------------
    |
    | When false, Iwu registers no routes, so the console page does not exist.
    |
    */

    'enabled' => env('IWU_ENABLED', true),

    /*
    |--------------------------------------------------------------------------
    | Routes
    |--------------------------------------------------------------------------
    |
    | The console lives at /{path} on the given domain (null means any
    | domain). Route names start with "iwu.", e.g. iwu.index and iwu.run.
    |
    | Every request goes through "middleware", then the "gate" (see below).
    | With "confirm_password" on, users must re-enter their password before
    | using the page. That needs the app's password.confirm route, which every
    | Laravel starter kit provides. Turn it off if your app has none.
    |
    | "throttle" limits how often commands can be run, as "attempts,minutes".
    | Set it to null for no limit.
    |
    */

    'path' => env('IWU_PATH', 'iwu'),

    'domain' => env('IWU_DOMAIN'),

    /* This app has no logins, so no "auth" or password confirmation: access is
       decided by the viewIwu gate alone (AppServiceProvider: local only). */
    'middleware' => ['web'],

    'confirm_password' => env('IWU_CONFIRM_PASSWORD', false),

    'throttle' => '30,1',

    /*
    |--------------------------------------------------------------------------
    | Gate
    |--------------------------------------------------------------------------
    |
    | The gate a user must pass to see the page and run commands. If your app
    | does not define it, Iwu defines one that only lets users in while the
    | app runs in the "local" environment. Define it in a service provider to
    | decide who gets in on other environments:
    |
    |     Gate::define('viewIwu', fn ($user) => $user->is_admin);
    |
    */

    'gate' => 'viewIwu',

    /*
    |--------------------------------------------------------------------------
    | Preset commands
    |--------------------------------------------------------------------------
    |
    | One-click commands shown on the page, keyed by a unique slug. "command"
    | is the artisan command without "php artisan". "group" sorts presets
    | into sections. With "confirm" true, users must confirm before it runs:
    | use it for commands that change data.
    |
    | Presets are trusted: they run even if "custom_commands.blocked" lists
    | them. Add your app's own commands here, and remove what you don't need.
    |
    */

    'presets' => [
        'process-queue' => [
            'group' => 'Queue',
            'label' => 'Process queued jobs',
            'description' => 'Work through waiting jobs, then stop. Stops taking new jobs after 50 seconds.',
            'command' => 'queue:work --stop-when-empty --max-time=50 --tries=3',
            'confirm' => false,
        ],
        'failed-jobs' => [
            'group' => 'Queue',
            'label' => 'List failed jobs',
            'description' => 'Show jobs that failed after all their attempts.',
            'command' => 'queue:failed',
            'confirm' => false,
        ],
        'retry-failed' => [
            'group' => 'Queue',
            'label' => 'Retry failed jobs',
            'description' => 'Put every failed job back on the queue. Run "Process queued jobs" afterwards.',
            'command' => 'queue:retry all',
            'confirm' => true,
        ],
        'migrate-status' => [
            'group' => 'Database',
            'label' => 'Migration status',
            'description' => 'List migrations and whether each has run.',
            'command' => 'migrate:status',
            'confirm' => false,
        ],
        'migrate' => [
            'group' => 'Database',
            'label' => 'Run migrations',
            'description' => 'Apply migrations that have not run yet.',
            'command' => 'migrate --force',
            'confirm' => true,
        ],
        'clear-caches' => [
            'group' => 'Caches',
            'label' => 'Clear caches',
            'description' => 'Clear the application cache and cached config, routes, events and views.',
            'command' => 'optimize:clear',
            'confirm' => false,
        ],
        'optimize' => [
            'group' => 'Caches',
            'label' => 'Optimize',
            'description' => 'Cache config, routes, events and views for faster requests.',
            'command' => 'optimize',
            'confirm' => false,
        ],
        'about' => [
            'group' => 'App',
            'label' => 'About',
            'description' => 'Show the environment, drivers and cache status.',
            'command' => 'about',
            'confirm' => false,
        ],
        'fetch-madison420ivy' => [
            'group' => 'Profiles',
            'label' => 'Fetch madison420ivy now',
            'description' => 'Register the profile if needed and refresh it in this request, then show the outcome, likes and revision. Calls OnlyFansAPI (cached responses cost no credits). Type "profiles:fetch <username> --sync" for another profile.',
            'command' => 'profiles:fetch madison420ivy --sync',
            'confirm' => true,
        ],
        'queue-madison420ivy' => [
            'group' => 'Profiles',
            'label' => 'Queue a refresh of madison420ivy',
            'description' => 'Register the profile if needed and queue a refresh for the Horizon workers. Does nothing if one is already pending.',
            'command' => 'profiles:fetch madison420ivy',
            'confirm' => false,
        ],
        'schedule-refreshes' => [
            'group' => 'Profiles',
            'label' => 'Queue due refreshes',
            'description' => 'Queue every profile that is due (24h above 100k likes, 72h otherwise) and has no refresh pending. The scheduler runs this every minute.',
            'command' => 'profiles:schedule-refreshes',
            'confirm' => false,
        ],
        'workload-fixed' => [
            'group' => 'Workload',
            'label' => 'Run the two-account workload (fixed job)',
            'description' => 'Busy and calm accounts against the local fake upstream, with a 429/500 storm on the busy one. Needs Horizon running and FANS_API_URL pointing at the fake upstream. Creates workload accounts and profiles.',
            'command' => 'workload:run --handler=v2',
            'confirm' => true,
        ],
        'workload-legacy' => [
            'group' => 'Workload',
            'label' => 'Run the two-account workload (legacy job)',
            'description' => 'The same workload against the original broken job, for the before/after comparison. Profiles end up with likes = 0.',
            'command' => 'workload:run --handler=legacy',
            'confirm' => true,
        ],
        'workload-crash' => [
            'group' => 'Workload',
            'label' => 'Kill a worker after its database write',
            'description' => 'Kills a Horizon worker right after it writes, waits for the job to be redelivered, then replays it. Needs REFRESH_CHAOS_ENABLED=true for both this app and Horizon.',
            'command' => 'workload:crash',
            'confirm' => true,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Typed commands
    |--------------------------------------------------------------------------
    |
    | Whether users may type any artisan command, besides the presets. Shell
    | commands can never run, and a leading "php artisan" is removed.
    |
    | "allowed": when not empty, only these commands may be typed.
    | "blocked": commands refused when typed, with the reason shown.
    |
    | In both lists, an entry ending in ":" matches every command starting
    | with it ("make:" covers make:model, make:controller, ...). Aliases are
    | checked by the command's real name too.
    |
    */

    'custom_commands' => [
        'enabled' => env('IWU_CUSTOM_COMMANDS', true),

        'allowed' => [],

        'blocked' => [
            'db:wipe' => 'it deletes every table.',
            'migrate:fresh' => 'it deletes every table.',
            'migrate:refresh' => 'it rolls back every migration, deleting data.',
            'migrate:reset' => 'it rolls back every migration, deleting data.',
            'migrate:rollback' => 'it can drop tables and lose data.',
            'down' => 'it takes the site down, including this page, so it could not be brought back up.',
            'key:generate' => 'it replaces APP_KEY, which logs everyone out and breaks encrypted data.',
            'tinker' => 'it is interactive and can run any PHP code.',
            'db' => 'it opens an interactive database client.',
            'serve' => 'it never ends.',
            'pail' => 'it never ends.',
            'schedule:work' => 'it never ends.',
            'queue:work' => 'it never ends on its own. Use a preset with --stop-when-empty instead.',
            'queue:listen' => 'it never ends.',
            'horizon' => 'it never ends.',
            'reverb:start' => 'it never ends.',
            'octane:start' => 'it never ends.',
            'env:' => 'it reads or writes secrets.',
            'make:' => 'it writes source files, which do nothing on a deployed app.',
            'install:' => 'it changes the project setup.',
            'vendor:publish' => 'it writes files into the project.',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Output
    |--------------------------------------------------------------------------
    |
    | Output longer than "max_output" bytes is cut off. Commands never wait
    | for input: prompts take their default answer.
    |
    */

    'max_output' => 65_536,

    /*
    |--------------------------------------------------------------------------
    | History
    |--------------------------------------------------------------------------
    |
    | Every run is saved with who ran it, the command, its output, exit code
    | and duration. "history" is how many recent runs the page shows.
    |
    | With "run_migrations" on, Iwu's migration runs with your app's own. Turn
    | it off if you publish the migration instead (tag: iwu-migrations).
    |
    | Until the table exists, the page still works: it shows a notice and the
    | latest output only. Running migrations from the page creates it.
    |
    */

    'record' => env('IWU_RECORD', true),

    'run_migrations' => true,

    'table' => 'iwu_runs',

    'connection' => env('IWU_DB_CONNECTION'),

    'history' => 20,

    /*
    |--------------------------------------------------------------------------
    | Page
    |--------------------------------------------------------------------------
    |
    | "title" shows in the header and browser tab. "links" adds header links,
    | such as back to your dashboard: give a "url" or a route name as "route".
    | "logout_route" adds a log-out button when that route exists.
    |
    | Publish the views (tag: iwu-views) to change the Blade shell the page
    | is mounted in. The page itself is a prebuilt Vue app; see the README.
    |
    */

    'title' => env('IWU_TITLE', 'console'),

    'links' => [
        ['label' => 'Profiles', 'route' => 'profiles.index'],
        ['label' => 'Logs', 'route' => 'log-viewer.index'],
    ],

    'logout_route' => 'logout',

];
