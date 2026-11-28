<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| HTTP API conventions (docs/api-conventions.md)
|--------------------------------------------------------------------------
|
| max_body_kilobytes  request bodies larger than this get a 413; routes that
|                     take uploads raise it for themselves.
| hsts_max_age        Strict-Transport-Security on HTTPS responses; 0 turns
|                     it off (only ever on a host that must fall back to HTTP).
|
*/

return [

    'max_body_kilobytes' => (int) env('API_MAX_BODY_KILOBYTES', 1024),

    'hsts_max_age' => (int) env('API_HSTS_MAX_AGE', 31_536_000),

];
