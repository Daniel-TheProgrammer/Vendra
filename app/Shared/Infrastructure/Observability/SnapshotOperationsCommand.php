<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Observability;

use Illuminate\Console\Command;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Writes one "ops.snapshot" log line with the current queue depths, failed
 * jobs and outbox backlog. Scheduled every minute; Grafana graphs and alerts
 * on these lines (docs/observability.md), so there is no metrics store to run.
 */
#[AsCommand(name: 'ops:snapshot')]
final class SnapshotOperationsCommand extends Command
{
    public const MESSAGE = 'ops.snapshot';

    protected $signature = 'ops:snapshot';

    protected $description = 'Log the current queue depths, failed jobs and outbox backlog';

    public function handle(OperationalSnapshot $snapshot, LoggerInterface $log): int
    {
        $metrics = $snapshot->measure();
        $log->info(self::MESSAGE, $metrics);

        $this->table(['Metric', 'Value'], array_map(
            static fn (string $name, int $value): array => [$name, $value],
            array_keys($metrics),
            $metrics,
        ));

        return self::SUCCESS;
    }
}
