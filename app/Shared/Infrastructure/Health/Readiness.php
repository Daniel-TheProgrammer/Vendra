<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Health;

use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Runs every health check and reports each component's status. A check that
 * throws marks its component failed and nothing else: one unreachable
 * dependency must not hide the state of the others.
 */
final readonly class Readiness
{
    public const OK = 'ok';

    public const DEGRADED = 'degraded';

    public const FAILED = 'failed';

    private const UNREACHABLE = 'unreachable';

    /**
     * @param  iterable<HealthCheck>  $checks
     */
    public function __construct(
        private iterable $checks,
        private LoggerInterface $logger,
    ) {}

    /**
     * @return array{status: self::OK|self::DEGRADED, checks: array<string, array{status: self::OK|self::FAILED, duration_ms: float, detail?: string}>}
     */
    public function report(): array
    {
        $components = [];
        $healthy = true;

        foreach ($this->checks as $check) {
            $started = hrtime(true);
            $detail = $this->failureOf($check);
            $component = ['status' => $detail === null ? self::OK : self::FAILED, 'duration_ms' => round((hrtime(true) - $started) / 1e6, 2)];

            if ($detail !== null) {
                $component['detail'] = $detail;
                $healthy = false;
            }

            $components[$check->name()] = $component;
        }

        return ['status' => $healthy ? self::OK : self::DEGRADED, 'checks' => $components];
    }

    private function failureOf(HealthCheck $check): ?string
    {
        try {
            $check->check();

            return null;
        } catch (Unhealthy $unhealthy) {
            $this->logger->warning('health.check_failed', ['check' => $check->name(), 'detail' => $unhealthy->getMessage()]);

            return $unhealthy->getMessage();
        } catch (Throwable $failure) {
            // The reason may name hosts or credentials: for the log only.
            $this->logger->error('health.check_failed', ['check' => $check->name(), 'detail' => self::UNREACHABLE, 'exception' => $failure]);

            return self::UNREACHABLE;
        }
    }
}
