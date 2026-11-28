<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| API rate limits (docs/rate-limits.md)
|--------------------------------------------------------------------------
|
| Tenants are limited by their plan (TenantPlan): every request of every
| member and API key of a tenant draws from one bucket. On top of that:
|
| api_key_default_share  the share of its tenant's rate an API key may use
|                        when it has no limit of its own, so one runaway
|                        integration cannot lock the tenant's people out.
| anonymous              per client IP, for requests without credentials and
|                        requests whose credentials are rejected.
|
| The buckets live in Redis. If Redis cannot be reached requests are let
| through (and the failure is reported): an outage of the limiter must not
| become an outage of the API.
|
*/

return [

    'enabled' => (bool) env('RATE_LIMITS_ENABLED', true),

    'redis_connection' => env('RATE_LIMITS_REDIS_CONNECTION', 'default'),

    'key_prefix' => env('RATE_LIMITS_KEY_PREFIX', 'rate-limit:'),

    'api_key_default_share' => 0.5,

    'anonymous' => [
        'per_minute' => (int) env('RATE_LIMITS_ANONYMOUS_PER_MINUTE', 60),
        'burst' => (int) env('RATE_LIMITS_ANONYMOUS_BURST', 30),
    ],

];
