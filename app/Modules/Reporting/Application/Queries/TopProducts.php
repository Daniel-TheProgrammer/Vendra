<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Application\Queries;

use App\Modules\Reporting\Application\Cache\ReportCache;
use App\Modules\Reporting\Domain\ReportPeriod;
use App\Shared\Domain\Money\Currency;
use App\Shared\Tenancy\TenantContext;
use Illuminate\Database\ConnectionInterface;

/**
 * The variants that sold most in a period, by line revenue or by units,
 * per currency (revenue in different currencies does not add up).
 */
final readonly class TopProducts
{
    public const NAME = 'top_products';

    public const MAX_LIMIT = 1000;

    public function __construct(
        private ConnectionInterface $db,
        private TenantContext $tenant,
        private ReportCache $cache,
    ) {}

    /**
     * @param  'revenue'|'units'  $rankBy
     * @return list<array{currency: string, variant_id: string, sku: string, name: string, orders_count: int, units: int, revenue_minor: int}>
     */
    public function __invoke(ReportPeriod $period, Currency $currency, string $rankBy = 'revenue', int $limit = 10): array
    {
        $tenantId = $this->tenant->id();
        $limit = max(1, min(self::MAX_LIMIT, $limit));

        return $this->cache->remember(
            $tenantId,
            self::NAME,
            [...$period->toArray(), 'currency' => $currency->value, 'by' => $rankBy, 'limit' => $limit],
            fn (): array => $this->compute($tenantId, $period, $currency, $rankBy, $limit),
        );
    }

    /**
     * @param  'revenue'|'units'  $rankBy
     * @return list<array{currency: string, variant_id: string, sku: string, name: string, orders_count: int, units: int, revenue_minor: int}>
     */
    private function compute(string $tenantId, ReportPeriod $period, Currency $currency, string $rankBy, int $limit): array
    {
        $rows = $this->db->table('product_sales_daily')
            ->where('tenant_id', $tenantId)
            ->where('currency', $currency->value)
            ->whereBetween('date', [$period->from->toDateString(), $period->to->toDateString()])
            ->select(['currency', 'variant_id'])
            ->selectRaw('(array_agg(sku ORDER BY date DESC))[1] AS sku, (array_agg(name ORDER BY date DESC))[1] AS name')
            ->selectRaw('sum(orders_count) AS orders_count, sum(units) AS units, sum(revenue_minor) AS revenue_minor')
            ->groupBy('currency', 'variant_id')
            ->orderByDesc($rankBy === 'units' ? 'units' : 'revenue_minor')
            ->orderByDesc($rankBy === 'units' ? 'revenue_minor' : 'units')
            ->orderBy('variant_id')
            ->limit($limit)
            ->get();

        return array_values(array_map(static function (object $row): array {
            /** @var object{currency: string, variant_id: string, sku: string, name: string, orders_count: int|string, units: int|string, revenue_minor: int|string} $row */
            return [
                'currency' => $row->currency,
                'variant_id' => $row->variant_id,
                'sku' => $row->sku,
                'name' => $row->name,
                'orders_count' => (int) $row->orders_count,
                'units' => (int) $row->units,
                'revenue_minor' => (int) $row->revenue_minor,
            ];
        }, $rows->all()));
    }
}
