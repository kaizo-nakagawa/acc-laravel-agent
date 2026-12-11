<?php

return [

    /*
    | Turn the agent off without removing it, for example in local development.
    */
    'enabled' => env('ACC_ENABLED', true),

    /*
    | The ACC base URL and this environment's ingest token. Make a token on the
    | application's page in ACC (Environment → Token agent).
    */
    'endpoint' => rtrim((string) env('ACC_ENDPOINT', ''), '/'),
    'token' => env('ACC_TOKEN'),

    /*
    | The deployed release, such as a commit SHA or tag. Errors are marked with
    | it, so ACC can tell which release introduced or fixed them.
    */
    'release' => env('ACC_RELEASE', env('SOURCE_COMMIT')),

    /*
    | Where events wait before they are sent, and the most the spool may hold.
    | Events past the limit are dropped, so a long ACC outage can't fill the disk.
    */
    'spool_path' => storage_path('acc'),
    'spool_max_bytes' => (int) env('ACC_SPOOL_MAX_BYTES', 20 * 1024 * 1024),

    /*
    | Send errors as soon as the response has gone out, instead of waiting for
    | the next acc:flush run. The scheduler still retries anything left over.
    */
    'send_errors_immediately' => env('ACC_SEND_ERRORS_IMMEDIATELY', true),

    'timeout' => 5,

    /*
    | What to record.
    */
    'record' => [
        'errors' => true,
        'auth' => true,           // login, logout, and failed logins
        'routes' => true,         // request counts and durations per route, per hour
    ],

    /*
    | Keys whose values never leave the application. A key matches when it
    | contains one of these words, ignoring case. ACC scrubs them again.
    */
    'scrub' => [
        'password', 'passwd', 'pwd', 'secret', 'token', 'authorization', 'cookie',
        'api_key', 'apikey', 'credit_card', 'card_number', 'cvv', 'session',
        'csrf', 'xsrf', 'private_key',
    ],

    /*
    | Maintenance mode and redirects switched on in ACC. acc:sync-config pulls
    | them every 30 seconds through the scheduler. Paths in "except" (as
    | Request::is patterns) are never blocked, such as a health check.
    */
    'control' => [
        'enabled' => env('ACC_CONTROL', true),
        'except' => [],
    ],

    /*
    | The user attribute to report as the user's name.
    */
    'user_name_attribute' => 'name',

];
