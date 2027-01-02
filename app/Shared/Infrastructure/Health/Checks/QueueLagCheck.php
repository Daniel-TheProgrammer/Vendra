<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Health\Checks;

use App\Shared\Infrastructure\Health\HealthCheck;
use App\Shared\Infrastructure\Health\Unhealthy;
use App\Shared\Infrastructure\Observability\OperationalSnapshot;
use Illuminate\Contracts\Config\Repository as Config;

/**
 * No queue's oldest waiting job is older than the threshold: the workers are
 * keeping up. An instance behind a backlog still answers requests, but what
 * they queue (payment events, webhooks) would not happen in time.
 */
final readonly class QueueLagCheck implements HealthCheck
{
    public function __construct(
        private OperationalSnapshot $snapshot,
        private Config $config,
    ) {}

    public function name(): string
    {
        return 'queue';
    }

    public function check(): void
    {
        $threshold = $this->config->integer('observability.health.queue_lag_seconds');

        foreach ($this->snapshot->queueLags() as $queue => $lag) {
            if ($lag > $threshold) {
                throw new Unhealthy(sprintf('The oldest job on "%s" has waited %d s (limit %d s).', $queue, $lag, $threshold));
            }
        }
    }
}
