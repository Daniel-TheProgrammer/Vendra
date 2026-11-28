<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Console;

use App\Modules\Reporting\Application\ReadModels\SalesReadModels;
use App\Modules\Tenancy\Application\Queries\AllTenantIds;
use App\Shared\Application\Clock\Clock;
use App\Shared\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Rebuilds daily_sales and product_sales_daily from the ledger and the
 * orders. Nightly over the recent past, which also picks up what events do
 * not announce (manual ledger entries); by hand with --from for history.
 */
final class RebuildSalesReportsCommand extends Command
{
    protected $signature = 'reports:rebuild
        {--tenant=* : Only these tenants (default: all)}
        {--from= : First UTC day, YYYY-MM-DD (default: --days ago)}
        {--days=35 : How many days back, when --from is not given}';

    protected $description = 'Rebuild the sales read models from the ledger, the source of truth';

    public function handle(SalesReadModels $readModels, TenantContext $context, AllTenantIds $allTenants, Clock $clock): int
    {
        $today = $clock->now()->utc()->startOfDay();
        $from = $this->option('from');

        if (is_string($from)) {
            $first = CarbonImmutable::createFromFormat('!Y-m-d', $from, 'UTC');

            if (! $first instanceof CarbonImmutable || $first->toDateString() !== $from || $first->greaterThan($today)) {
                $this->components->error('--from is a past UTC day, YYYY-MM-DD.');

                return self::FAILURE;
            }
        } else {
            $first = $today->subDays(max(0, (int) $this->option('days')));
        }

        /** @var list<string> $tenants */
        $tenants = $this->option('tenant');
        $started = hrtime(true);
        $count = 0;

        foreach ($tenants === [] ? $allTenants() : $tenants as $tenantId) {
            $context->runAs($tenantId, static fn (): int => $readModels->refresh($first, $today));
            $count++;
        }

        $this->components->info(sprintf(
            'Rebuilt %s to %s for %d tenant(s) in %.1f s.',
            $first->toDateString(),
            $today->toDateString(),
            $count,
            (hrtime(true) - $started) / 1e9,
        ));

        return self::SUCCESS;
    }
}
