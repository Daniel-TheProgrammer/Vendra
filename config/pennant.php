<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Feature flags (docs/feature-flags.md)
|--------------------------------------------------------------------------
|
| Flags are per tenant and kept in the "features" table. The flags
| themselves, and what a tenant gets before anyone decides otherwise, are in
| App\Shared\Infrastructure\Features\Feature and "defaults" below.
|
*/

return [

    'default' => env('PENNANT_STORE', 'database'),

    'stores' => [
        'array' => [
            'driver' => 'array',
        ],

        'database' => [
            'driver' => 'database',
            'connection' => null,
            'table' => 'features',
        ],
    ],

    'defaults' => [
        'api_v2' => (bool) env('FEATURE_API_V2', true),
        'reporting_cache' => (bool) env('FEATURE_REPORTING_CACHE', true),
    ],

];
