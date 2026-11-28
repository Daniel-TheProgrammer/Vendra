<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| HTTP API conventions (docs/api-conventions.md, ADR 0013)
|--------------------------------------------------------------------------
|
| versions            every version served, oldest first. Each module's
|                     Http/routes.php is served under every version; a
|                     version's changes live in Http/routes.<version>.php and
|                     replace the routes they redeclare.
| deprecations        route name => since (date), sunset (date) and the
|                     successor path. Responses announce it with Deprecation,
|                     Sunset and Link; from the sunset on the route is a 410.
| max_body_kilobytes  request bodies larger than this get a 413; routes that
|                     take uploads raise it for themselves.
| hsts_max_age        Strict-Transport-Security on HTTPS responses; 0 turns
|                     it off (only ever on a host that must fall back to HTTP).
|
*/

return [

    'versions' => ['v1', 'v2'],

    'deprecations' => [
        // v2 reports the plan with its limits (ADR 0013).
        'api.v1.tenant.show' => [
            'since' => '2026-11-28',
            'sunset' => '2027-05-31',
            'successor' => '/api/v2/tenant',
        ],
    ],

    'max_body_kilobytes' => (int) env('API_MAX_BODY_KILOBYTES', 1024),

    'hsts_max_age' => (int) env('API_HSTS_MAX_AGE', 31_536_000),

];
