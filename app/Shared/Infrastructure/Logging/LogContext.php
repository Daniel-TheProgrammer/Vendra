<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Logging;

/**
 * The correlation fields every log line carries when they are known. Most
 * are held in Laravel's Context: the request id, the tenant and who acted
 * travel with queued jobs, so a job's lines are found from the request that
 * caused it; job and command name one unit of work and are dropped when a
 * job is dispatched (ObservabilityServiceProvider). The route is read from
 * the current request (AddRoute), and the trace and span ids from the
 * active span, as each line is written.
 */
final class LogContext
{
    public const REQUEST_ID = 'request_id';

    public const TENANT_ID = 'tenant_id';

    public const USER_ID = 'user_id';

    public const API_KEY_ID = 'api_key_id';

    public const ROUTE = 'route';

    public const JOB = 'job';

    public const COMMAND = 'command';

    public const TRACE_ID = 'trace_id';

    public const SPAN_ID = 'span_id';

    /** In the order they appear on a line. */
    public const FIELDS = [
        self::REQUEST_ID,
        self::TENANT_ID,
        self::USER_ID,
        self::API_KEY_ID,
        self::ROUTE,
        self::JOB,
        self::COMMAND,
        self::TRACE_ID,
        self::SPAN_ID,
    ];

    /** What belongs to the unit of work that set it, not to the work it starts. */
    public const NOT_INHERITED = [self::JOB, self::COMMAND];
}
