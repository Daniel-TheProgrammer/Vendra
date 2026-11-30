<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Health;

use Throwable;

/**
 * One thing the API needs in order to serve traffic. Checks are tagged
 * HealthCheck::TAG in the container; a module contributes the checks for
 * what it owns (docs/observability.md).
 */
interface HealthCheck
{
    public const TAG = 'health.checks';

    /**
     * The component's key in the readiness report: lowercase, stable.
     */
    public function name(): string;

    /**
     * Returns when the component is usable.
     *
     * @throws Unhealthy when it answers but is not fit for traffic; the
     *                   message is shown to whoever asks
     * @throws Throwable when it cannot be reached; logged, never shown
     */
    public function check(): void;
}
