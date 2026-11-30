<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Observability (docs/observability.md)
|--------------------------------------------------------------------------
|
| queues  the queues whose depth is measured by ops:snapshot.
|
| Tracing is configured by the OpenTelemetry SDK's own OTEL_* environment
| variables (compose.yaml, .env.example), not here.
|
*/

return [

    'queues' => ['default'],

];
