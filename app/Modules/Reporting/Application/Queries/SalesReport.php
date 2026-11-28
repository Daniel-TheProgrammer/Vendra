<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Application\Queries;

use App\Modules\Reporting\Application\Cache\ReportCache;
use App\Modules\Reporting\Domain\Granularity;
use App\Modules\Reporting\Domain\ReportPeriod;
use App\Shared\Domain\Money\Currency;
use App\Shared\Tenancy\TenantContext;
use Illuminate\Database\ConnectionInterface;

/**
 * Sales of the current tenant per day, week or month and currency, from the
 * daily_sales read model. Periods without sales are absent.
 */
final readonly class SalesReport
{
    public const NAME = 'sales';

    public function __construct(
        private ConnectionInterface $db,
        private TenantContext $tenant,
        private ReportCache $cache,
    ) {}

    /**
     * @return list<array{period: string, currency: string, orders_count: int, gross_minor: int, cancelled_minor: int, refunds_minor: int, net_minor: int}>
     */
    public function __invoke(ReportPeriod $period, Granularity $granularity, ?Currency $currency = null): array
    {
        $tenantId = $this->tenant->id();

        return $this->cache->remember(
            $tenantId,
            self::NAME,
            [...$period->toArray(), 'group_by' => $granularity->value, 'currency' => $currency?->value],
            fn (): array => $this->compute($tenantId, $period, $granularity, $currency),
        );
    }

    /**
     * @return list<array{period: string, currency: string, orders_count: int, gross_minor: int, cancelled_minor: int, refunds_minor: int, net_minor: int}>
     */
    private function compute(string $tenantId, ReportPeriod $period, Granularity $granularity, ?Currency $currency): array
    {
        // The granularity is an enum value, never input: safe in SQL.
        $bucket = sprintf("to_char(date_trunc('%s', date), 'YYYY-MM-DD')", $granularity->value);

        $rows = $this->db->table('daily_sales')
            ->where('tenant_id', $tenantId)
            ->whereBetween('date', [$period->from->toDateString(), $period->to->toDateString()])
            ->when($currency instanceof Currency, static fn ($query) => $query->where('currency', $currency?->value))
            ->selectRaw($bucket.' AS period, currency')
            ->selectRaw('sum(orders_count) AS orders_count, sum(gross_minor) AS gross_minor, sum(cancelled_minor) AS cancelled_minor')
            ->selectRaw('sum(refunds_minor) AS refunds_minor, sum(net_minor) AS net_minor')
            ->groupByRaw($bucket.', currency')
            ->orderBy('period')
            ->orderBy('currency')
            ->get();

        return array_values(array_map(static function (object $row): array {
            /** @var object{period: string, currency: string, orders_count: int|string, gross_minor: int|string, cancelled_minor: int|string, refunds_minor: int|string, net_minor: int|string} $row */
            return [
                'period' => $row->period,
                'currency' => $row->currency,
                'orders_count' => (int) $row->orders_count,
                'gross_minor' => (int) $row->gross_minor,
                'cancelled_minor' => (int) $row->cancelled_minor,
                'refunds_minor' => (int) $row->refunds_minor,
                'net_minor' => (int) $row->net_minor,
            ];
        }, $rows->all()));
    }
}
