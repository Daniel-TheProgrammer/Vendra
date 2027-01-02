<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Application\Exports;

use App\Modules\Reporting\Application\Queries\SalesReport;
use App\Modules\Reporting\Application\Queries\TopProducts;
use App\Modules\Reporting\Domain\ExportableReport;
use App\Modules\Reporting\Domain\Granularity;
use App\Modules\Reporting\Domain\ReportPeriod;
use App\Shared\Domain\Money\Currency;
use App\Shared\Domain\Money\Money;
use App\Shared\Tenancy\TenantContext;
use Generator;
use Illuminate\Database\ConnectionInterface;

/**
 * The rows of an export, header first, as CSV cells. Amounts are decimal
 * strings in the row's currency, as in the API.
 */
final readonly class ExportRows
{
    public function __construct(
        private SalesReport $sales,
        private TopProducts $topProducts,
        private ConnectionInterface $db,
        private TenantContext $tenant,
    ) {}

    /**
     * @param  array<string, string|int|null>  $parameters  validated when the export was requested
     * @return Generator<int, list<string|int>>
     */
    public function of(ExportableReport $report, array $parameters): Generator
    {
        $period = ReportPeriod::between((string) $parameters['from'], (string) $parameters['to']);
        $currency = isset($parameters['currency']) ? Currency::from((string) $parameters['currency']) : null;

        return match ($report) {
            ExportableReport::Sales => $this->sales($period, Granularity::from((string) ($parameters['group_by'] ?? 'day')), $currency),
            ExportableReport::TopProducts => $this->topProducts($period, $currency ?? Currency::USD, (string) ($parameters['by'] ?? 'revenue') === 'units' ? 'units' : 'revenue', (int) ($parameters['limit'] ?? TopProducts::MAX_LIMIT)),
            ExportableReport::ProductSales => $this->productSales($period, $currency),
        };
    }

    /**
     * @return Generator<int, list<string|int>>
     */
    private function sales(ReportPeriod $period, Granularity $granularity, ?Currency $currency): Generator
    {
        yield ['period_start', 'currency', 'orders', 'gross', 'cancelled', 'refunds', 'net'];

        foreach (($this->sales)($period, $granularity, $currency) as $row) {
            $money = $this->formatter($row['currency']);
            yield [$row['period'], $row['currency'], $row['orders_count'], $money($row['gross_minor']), $money($row['cancelled_minor']), $money($row['refunds_minor']), $money($row['net_minor'])];
        }
    }

    /**
     * @param  'revenue'|'units'  $rankBy
     * @return Generator<int, list<string|int>>
     */
    private function topProducts(ReportPeriod $period, Currency $currency, string $rankBy, int $limit): Generator
    {
        yield ['rank', 'variant_id', 'sku', 'name', 'currency', 'orders', 'units', 'revenue'];

        foreach (($this->topProducts)($period, $currency, $rankBy, $limit) as $rank => $row) {
            yield [$rank + 1, $row['variant_id'], $row['sku'], $row['name'], $row['currency'], $row['orders_count'], $row['units'], $this->formatter($row['currency'])($row['revenue_minor'])];
        }
    }

    /**
     * Every product_sales_daily row of the period: the raw daily figures.
     *
     * @return Generator<int, list<string|int>>
     */
    private function productSales(ReportPeriod $period, ?Currency $currency): Generator
    {
        yield ['date', 'currency', 'variant_id', 'sku', 'name', 'orders', 'units', 'revenue'];

        $rows = $this->db->table('product_sales_daily')
            ->where('tenant_id', $this->tenant->id())
            ->whereBetween('date', [$period->from->toDateString(), $period->to->toDateString()])
            ->when($currency instanceof Currency, static fn ($query) => $query->where('currency', $currency?->value))
            ->orderBy('date')
            ->orderBy('currency')
            ->orderBy('variant_id')
            ->lazy(1000);

        foreach ($rows as $row) {
            /** @var object{date: string, currency: string, variant_id: string, sku: string, name: string, orders_count: int|string, units: int|string, revenue_minor: int|string} $row */
            yield [$row->date, $row->currency, $row->variant_id, $row->sku, $row->name, (int) $row->orders_count, (int) $row->units, $this->formatter($row->currency)((int) $row->revenue_minor)];
        }
    }

    /**
     * @return callable(int): string
     */
    private function formatter(string $currency): callable
    {
        $unit = Currency::from($currency);

        return static fn (int $minor): string => Money::of($minor, $unit)->toDecimal();
    }
}
