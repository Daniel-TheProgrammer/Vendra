<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Shared\Infrastructure\Health\Readiness;
use Illuminate\Http\JsonResponse;

/**
 * Readiness: can this instance serve traffic right now? 200 when every
 * dependency is usable, 503 with the failing components otherwise. Docker's
 * health check and the deploy script decide on the status code alone.
 *
 * Liveness is GET /up, which touches nothing: a process that answers it
 * should not be restarted just because Redis is down.
 */
final class HealthController
{
    public function __invoke(Readiness $readiness): JsonResponse
    {
        $report = $readiness->report();

        return new JsonResponse(
            $report,
            $report['status'] === Readiness::OK ? JsonResponse::HTTP_OK : JsonResponse::HTTP_SERVICE_UNAVAILABLE,
            ['Cache-Control' => 'no-store'],
        );
    }
}
