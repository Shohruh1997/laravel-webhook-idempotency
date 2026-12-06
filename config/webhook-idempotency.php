<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Default Receipt Store Driver
    |--------------------------------------------------------------------------
    |
    | Supported drivers: "database", "redis", "array"
    |
    */
    'driver' => env('WEBHOOK_IDEMPOTENCY_DRIVER', 'database'),

    /*
    |--------------------------------------------------------------------------
    | Database Receipt Store
    |--------------------------------------------------------------------------
    |
    | Configures the database connection and table used when the "database"
    | driver is active. When connection is null, Laravel's default database
    | connection is used.
    |
    */
    'database' => [
        'connection' => env('WEBHOOK_IDEMPOTENCY_DB_CONNECTION', null),
        'table' => env('WEBHOOK_IDEMPOTENCY_TABLE', 'webhook_receipts'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Redis Receipt Store
    |--------------------------------------------------------------------------
    |
    | Configures the Redis connection, key prefix, and retention TTL (in
    | seconds; default 30 days = 2,592,000 seconds) when the "redis" driver
    | is active.
    |
    */
    'redis' => [
        'connection' => env('WEBHOOK_IDEMPOTENCY_REDIS_CONNECTION', 'default'),
        'prefix' => env('WEBHOOK_IDEMPOTENCY_REDIS_PREFIX', 'webhook_idempotency:'),
        'ttl_seconds' => 2592000,
    ],

    /*
    |--------------------------------------------------------------------------
    | Stale Processing Lock Timeout
    |--------------------------------------------------------------------------
    |
    | Number of seconds after which an unfinished "processing" receipt is
    | considered stale and eligible for atomic takeover by a retry attempt.
    |
    */
    'stale_after_seconds' => 300,

    /*
    |--------------------------------------------------------------------------
    | Default Retention Period
    |--------------------------------------------------------------------------
    |
    | Default number of days completed receipts are retained when running the
    | `webhook-idempotency:purge` Artisan command without an explicit --days.
    |
    */
    'retention_days' => 30,

    /*
    |--------------------------------------------------------------------------
    | HTTP Middleware Options
    |--------------------------------------------------------------------------
    |
    | Controls key extraction headers, replay indicator header, error HTTP
    | status codes, and response headers persisted for idempotent replay.
    |
    */
    'middleware' => [
        'headers' => [
            'X-Webhook-Id',
            'Idempotency-Key',
        ],
        'replay_header' => 'X-Webhook-Idempotency-Replay',
        'in_progress_status' => 409,
        'missing_key_status' => 400,
        'stored_headers' => [
            'Content-Type',
        ],
    ],
];
