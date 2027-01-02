<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Application\ReadModels;

use App\Modules\Orders\Application\Queries\OrderSnapshot;
use App\Modules\Orders\Application\Queries\OrderSnapshots;
use App\Shared\Application\Clock\Clock;
use App\Shared\Tenancy\TenantContext;
use Carbon\CarbonImmutable;

/**
 * After something happened to an order's money, refreshes every day that
 * can have changed: from the earlier of when the order was placed (its
 * product sales) and when the event happened, to today (the ledger posts a
 * reversal when it processes the event, which may be later).
 */
final readonly class RefreshSalesForOrder
{
    /** A refresh never reaches back further; the nightly rebuild does. */
    private const MAX_DAYS_BACK = 400;

    public function __construct(
        private SalesReadModels $readModels,
        private OrderSnapshots $orders,
        private TenantContext $tenant,
        private Clock $clock,
    ) {}

    public function __invoke(string $tenantId, string $orderId, CarbonImmutable $occurredAt): void
    {
        $this->tenant->runAs($tenantId, function () use ($orderId, $occurredAt): void {
            $today = $this->clock->now()->utc()->startOfDay();
            $order = $this->orders->find($orderId);
            $first = $order instanceof OrderSnapshot ? $occurredAt->min($order->placedAt) : $occurredAt;

            $this->readModels->refresh($first->utc()->max($today->subDays(self::MAX_DAYS_BACK)), $today);
        });
    }
}
