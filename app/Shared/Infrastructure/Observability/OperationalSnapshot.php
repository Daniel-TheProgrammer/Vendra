<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Observability;

use App\Shared\Application\Clock\Clock;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Queue\Factory as Queues;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Queue\Failed\CountableFailedJobProvider;
use Illuminate\Queue\Failed\FailedJobProviderInterface;
use stdClass;

/**
 * The state of the background machinery at one instant: how much work is
 * waiting and how far behind it is. Logged every minute (ops:snapshot) for
 * the dashboards and alerts, and read by the readiness check.
 *
 * Everything else the dashboards show is counted from log lines as it
 * happens (requests, failed jobs, webhook deliveries); these are the values
 * that only exist as a level, not as events.
 */
final readonly class OperationalSnapshot
{
    public function __construct(
        private Queues $queues,
        private FailedJobProviderInterface $failedJobs,
        private ConnectionInterface $database,
        private Clock $clock,
        private Config $config,
    ) {}

    /**
     * @return array<string, int>
     */
    public function measure(): array
    {
        return [
            ...$this->queueDepths(),
            'failed_jobs' => $this->failedJobs instanceof CountableFailedJobProvider ? $this->failedJobs->count() : 0,
            ...$this->outbox(),
        ];
    }

    /**
     * Jobs waiting, delayed or reserved, per queue.
     *
     * @return array<string, int>
     */
    public function queueDepths(): array
    {
        $connection = $this->queues->connection();
        $depths = [];

        foreach ($this->config->array('observability.queues', ['default']) as $queue) {
            if (is_string($queue)) {
                $depths['queue_depth_'.str_replace('-', '_', $queue)] = $connection->size($queue);
            }
        }

        return $depths;
    }

    /**
     * Events recorded but not yet published (ADR 0010): how many are due, how
     * long the oldest has waited, and how many were given up on.
     *
     * @return array{outbox_pending: int, outbox_lag_seconds: int, outbox_dead: int}
     */
    public function outbox(): array
    {
        $now = $this->clock->now();
        $row = $this->database->selectOne(
            'SELECT count(*) FILTER (WHERE dead_at IS NULL AND available_at <= ?) AS pending,
                    min(recorded_at) FILTER (WHERE dead_at IS NULL AND available_at <= ?) AS oldest,
                    count(*) FILTER (WHERE dead_at IS NOT NULL) AS dead
               FROM outbox_messages
              WHERE published_at IS NULL',
            [$now->utc()->format('Y-m-d H:i:s.uP'), $now->utc()->format('Y-m-d H:i:s.uP')],
        );

        if (! $row instanceof stdClass) {
            return ['outbox_pending' => 0, 'outbox_lag_seconds' => 0, 'outbox_dead' => 0];
        }

        return [
            'outbox_pending' => (int) $row->pending,
            'outbox_lag_seconds' => is_string($row->oldest) ? max(0, (int) CarbonImmutable::parse($row->oldest)->diffInSeconds($now)) : 0,
            'outbox_dead' => (int) $row->dead,
        ];
    }
}
