<?php

declare(strict_types=1);

use App\Shared\Infrastructure\Queue\QueueName;

/*
|--------------------------------------------------------------------------
| Observability (docs/observability.md)
|--------------------------------------------------------------------------
|
| queues  the queues whose depth is measured by ops:snapshot and whose lag
|         is checked by GET /health.
| health  queue_lag_seconds: the oldest waiting job may be this old before
|         the instance reports itself degraded.
|
| Tracing is configured by the OpenTelemetry SDK's own OTEL_* environment
| variables (compose.yaml, .env.example), not here.
|
*/

return [

    'queues' => QueueName::ALL,

    'health' => [
        'queue_lag_seconds' => (int) env('HEALTH_QUEUE_LAG_SECONDS', 300),
    ],

];
