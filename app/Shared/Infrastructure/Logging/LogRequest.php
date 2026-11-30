<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Logging;

use Closure;
use Illuminate\Http\Request;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * One line per request, written when it has been answered: the access log
 * the dashboards are built from (requests per second, latency by route,
 * error rate). The route, tenant and principal are on the line already
 * (LogContext); the path is left out, as it holds ids and signed tokens.
 */
final readonly class LogRequest
{
    public const MESSAGE = 'http.request';

    /** Probes arrive every few seconds and say nothing. */
    private const SILENT_PATHS = ['up', 'health'];

    public function __construct(
        private LoggerInterface $logger,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $startedAt = hrtime(true);
        $response = $next($request);

        if (! in_array($request->path(), self::SILENT_PATHS, true)) {
            $this->logger->info(self::MESSAGE, [
                // Set by ResolveTenant, whose context is gone by now.
                LogContext::TENANT_ID => $request->attributes->get(LogContext::TENANT_ID),
                'method' => $request->getMethod(),
                'status' => $response->getStatusCode(),
                'duration_ms' => round((hrtime(true) - $startedAt) / 1_000_000, 2),
            ]);
        }

        return $response;
    }
}
