<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Cross-origin requests (docs/api-conventions.md)
|--------------------------------------------------------------------------
|
| Browsers may call the API only from the origins listed in
| CORS_ALLOWED_ORIGINS (comma-separated, exact scheme://host[:port]). Empty
| means no browser origin at all, which is the default: server-to-server
| clients do not need CORS. Never "*": every environment names its origins.
|
| Credentials are bearer tokens in a header, never cookies, so
| supports_credentials stays off.
|
*/

$origins = array_values(array_filter(array_map(trim(...), explode(',', (string) env('CORS_ALLOWED_ORIGINS', '')))));

return [

    'paths' => ['api/*'],

    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'],

    'allowed_origins' => array_values(array_diff($origins, ['*'])),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['Accept', 'Authorization', 'Content-Type', 'Idempotency-Key', 'If-Match', 'If-None-Match', 'X-Request-Id'],

    'exposed_headers' => [
        'Deprecation', 'ETag', 'Idempotent-Replayed', 'Link', 'Location',
        'RateLimit-Limit', 'RateLimit-Remaining', 'RateLimit-Reset', 'Retry-After',
        'Sunset', 'X-Request-Id',
    ],

    'max_age' => 600,

    'supports_credentials' => false,

];
