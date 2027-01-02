<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Infrastructure\Jobs;

use App\Modules\Reporting\Application\ReadModels\RefreshSalesForOrder;
use App\Shared\Infrastructure\Queue\QueueName;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Refreshes the sales read models after a change to an order's money. Safe
 * to run any number of times, in any order: it recomputes whole days from
 * the ledger and the orders.
 */
final class RefreshSalesReport implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 60, 300, 1800];

    public function __construct(
        public readonly string $tenantId,
        public readonly string $orderId,
        public readonly string $occurredAt,
    ) {
        $this->onQueue(QueueName::REPORTS);
    }

    public function handle(RefreshSalesForOrder $refresh): void
    {
        $refresh($this->tenantId, $this->orderId, CarbonImmutable::parse($this->occurredAt));
    }
}
