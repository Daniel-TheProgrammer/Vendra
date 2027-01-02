<?php

declare(strict_types=1);

namespace App\Modules\Reporting;

use App\Modules\Orders\Domain\Events\OrderCancelled;
use App\Modules\Orders\Domain\Events\OrderPlaced;
use App\Modules\Orders\Domain\Events\OrderRefunded;
use App\Modules\Payments\Domain\Events\PaymentCaptured;
use App\Modules\Payments\Domain\Events\RefundIssued;
use App\Modules\Reporting\Console\PruneReportExportsCommand;
use App\Modules\Reporting\Console\RebuildSalesReportsCommand;
use App\Modules\Reporting\Infrastructure\Listeners\RefreshSalesOnMoneyEvents;
use App\Shared\Infrastructure\Module\ModuleServiceProvider;
use Illuminate\Support\Facades\Event;

final class ReportingServiceProvider extends ModuleServiceProvider
{
    protected function moduleName(): string
    {
        return 'Reporting';
    }

    protected function moduleCommands(): array
    {
        return [RebuildSalesReportsCommand::class, PruneReportExportsCommand::class];
    }

    public function boot(): void
    {
        parent::boot();

        // Every event after which the ledger or the order lines say
        // something new about sales, refunds or cash.
        Event::listen([
            OrderPlaced::class,
            OrderCancelled::class,
            OrderRefunded::class,
            PaymentCaptured::class,
            RefundIssued::class,
        ], RefreshSalesOnMoneyEvents::class);
    }
}
