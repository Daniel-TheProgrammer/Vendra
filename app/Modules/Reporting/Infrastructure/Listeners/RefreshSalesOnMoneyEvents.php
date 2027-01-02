<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Infrastructure\Listeners;

use App\Modules\Orders\Domain\Events\OrderEvent;
use App\Modules\Payments\Domain\Events\PaymentEvent;
use App\Modules\Reporting\Infrastructure\Jobs\RefreshSalesReport;

/**
 * Order and payment events that move money queue a refresh of the sales
 * read models (which also busts the tenant's cached reports). Queued after
 * the relay commits, so the ledger entries of the same event are there.
 */
final readonly class RefreshSalesOnMoneyEvents
{
    public function handle(OrderEvent|PaymentEvent $event): void
    {
        RefreshSalesReport::dispatch(
            $event->tenantId,
            $event->orderId,
            $event->occurredAt->toIso8601ZuluString('microsecond'),
        )->afterCommit();
    }
}
