<?php

declare(strict_types=1);

use App\Http\Middleware\AuthorizeHorizon;
use App\Shared\Infrastructure\Queue\QueueName;

/*
|--------------------------------------------------------------------------
| Horizon (docs/observability.md, docs/runbooks/queue-backlog.md)
|--------------------------------------------------------------------------
|
| One supervisor per queue (QueueName), so each has its own workers and a
| flood on one cannot starve another. The numbers below are per environment
| and can be raised without a release through HORIZON_*_MAX_PROCESSES.
|
| dashboard  /horizon, behind AuthorizeHorizon: open in development, HTTP
|            Basic (credentials below) elsewhere, absent when none are set.
| waits      seconds a queue's jobs may wait before Horizon notifies
|            (notify below). GET /health and the Grafana "Queue lag" rule
|            watch the same thing from outside the workers.
| timeouts   a supervisor's timeout exceeds the longest job on its queue and
|            stays under queue.connections.redis.retry_after, or a slow job
|            would be handed to a second worker while the first still runs.
|
*/

return [

    'name' => env('HORIZON_NAME', 'Vendra'),

    'domain' => env('HORIZON_DOMAIN'),

    'path' => env('HORIZON_PATH', 'horizon'),

    'use' => 'default',

    'prefix' => env('HORIZON_PREFIX', 'vendra_horizon:'),

    'middleware' => [AuthorizeHorizon::class],

    'dashboard' => [
        'open_environments' => ['local', 'testing'],
        'username' => env('HORIZON_USERNAME'),
        'password' => env('HORIZON_PASSWORD'),
    ],

    'notify' => [
        'email' => env('HORIZON_ALERT_EMAIL'),
        'slack_webhook_url' => env('HORIZON_ALERT_SLACK_WEBHOOK_URL'),
        'slack_channel' => env('HORIZON_ALERT_SLACK_CHANNEL'),
    ],

    'waits' => [
        'redis:'.QueueName::CRITICAL => 30,
        'redis:'.QueueName::DEFAULT => 120,
        'redis:'.QueueName::WEBHOOKS => 120,
        'redis:'.QueueName::REPORTS => 600,
    ],

    // Minutes.
    'trim' => [
        'recent' => 60,
        'pending' => 60,
        'completed' => 60,
        'recent_failed' => 10080,
        'failed' => 10080,
        'monitored' => 10080,
    ],

    'silenced' => [],

    'silenced_tags' => [],

    'metrics' => [
        'trim_snapshots' => [
            'job' => 24,
            'queue' => 24,
        ],
    ],

    'fast_termination' => false,

    // Megabytes, for the master process.
    'memory_limit' => 64,

    'defaults' => [
        'critical' => [
            'connection' => 'redis',
            'queue' => [QueueName::CRITICAL],
            'balance' => 'auto',
            'autoScalingStrategy' => 'time',
            'minProcesses' => 1,
            'maxProcesses' => 2,
            'maxTime' => 3600,
            'maxJobs' => 1000,
            'memory' => 256,
            'tries' => 3,
            'timeout' => 90,
            'nice' => 0,
        ],
        'default' => [
            'connection' => 'redis',
            'queue' => [QueueName::DEFAULT],
            'balance' => 'auto',
            'autoScalingStrategy' => 'time',
            'minProcesses' => 1,
            'maxProcesses' => 2,
            'maxTime' => 3600,
            'maxJobs' => 1000,
            'memory' => 256,
            'tries' => 3,
            'timeout' => 90,
            'nice' => 0,
        ],
        'webhooks' => [
            'connection' => 'redis',
            'queue' => [QueueName::WEBHOOKS],
            'balance' => 'auto',
            'autoScalingStrategy' => 'time',
            'minProcesses' => 1,
            'maxProcesses' => 2,
            'maxTime' => 3600,
            'maxJobs' => 1000,
            'memory' => 256,
            'tries' => 1,
            'timeout' => 60,
            'nice' => 0,
        ],
        'reports' => [
            'connection' => 'redis',
            'queue' => [QueueName::REPORTS],
            'balance' => 'auto',
            'autoScalingStrategy' => 'time',
            'minProcesses' => 1,
            'maxProcesses' => 1,
            'maxTime' => 3600,
            'maxJobs' => 200,
            'memory' => 512,
            'tries' => 3,
            'timeout' => 660,
            // Exports are heavy and nobody is waiting on a socket for them.
            'nice' => 5,
        ],
    ],

    'environments' => [
        'production' => [
            'critical' => ['maxProcesses' => (int) env('HORIZON_CRITICAL_MAX_PROCESSES', 6), 'balanceMaxShift' => 2, 'balanceCooldown' => 3],
            'default' => ['maxProcesses' => (int) env('HORIZON_DEFAULT_MAX_PROCESSES', 6), 'balanceMaxShift' => 1, 'balanceCooldown' => 3],
            'webhooks' => ['maxProcesses' => (int) env('HORIZON_WEBHOOKS_MAX_PROCESSES', 8), 'balanceMaxShift' => 2, 'balanceCooldown' => 3],
            'reports' => ['maxProcesses' => (int) env('HORIZON_REPORTS_MAX_PROCESSES', 2), 'balanceMaxShift' => 1, 'balanceCooldown' => 5],
        ],

        'staging' => [
            'critical' => ['maxProcesses' => (int) env('HORIZON_CRITICAL_MAX_PROCESSES', 2)],
            'default' => ['maxProcesses' => (int) env('HORIZON_DEFAULT_MAX_PROCESSES', 2)],
            'webhooks' => ['maxProcesses' => (int) env('HORIZON_WEBHOOKS_MAX_PROCESSES', 2)],
            'reports' => ['maxProcesses' => (int) env('HORIZON_REPORTS_MAX_PROCESSES', 1)],
        ],

        // One process each: a laptop runs four workers, not twenty.
        'local' => [
            'critical' => ['maxProcesses' => 1],
            'default' => ['maxProcesses' => 1],
            'webhooks' => ['maxProcesses' => 1],
            'reports' => ['maxProcesses' => 1],
        ],
    ],

    'watch' => [
        'app',
        'bootstrap',
        'config/**/*.php',
        'routes',
        'composer.lock',
        '.env',
    ],

];
