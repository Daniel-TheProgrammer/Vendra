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

    /*
     * docs/openapi.yaml (php artisan openapi:generate; docs/api-conventions.md).
     * exclude lists routes, by name without the version, that are not part
     * of the client API: callbacks from payment providers.
     */
    'openapi' => [
        'version' => '0.9.0',
        'description' => <<<'MD'
            The Vendra commerce and billing API. Conventions shared by every
            endpoint (pagination, sorting, sparse fields, idempotency, ETags,
            rate limits, versioning and Problem Details errors) are described
            in docs/api-conventions.md.
            MD,
        'exclude' => ['webhooks.stripe'],
    ],

    /*
     * The docs page and document at /docs. Open in the environments listed;
     * elsewhere behind HTTP Basic credentials, and absent (404) without them.
     */
    'docs' => [
        'open_environments' => ['local', 'testing'],
        'username' => env('API_DOCS_USERNAME'),
        'password' => env('API_DOCS_PASSWORD'),
    ],

    'max_body_kilobytes' => (int) env('API_MAX_BODY_KILOBYTES', 1024),

    'hsts_max_age' => (int) env('API_HSTS_MAX_AGE', 31_536_000),

];
