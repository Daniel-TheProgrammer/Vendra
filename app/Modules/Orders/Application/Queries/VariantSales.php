<?php

declare(strict_types=1);

namespace App\Modules\Orders\Application\Queries;

use App\Modules\Orders\Domain\OrderStatus;
use App\Shared\Domain\Money\Currency;
use App\Shared\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;

/**
 * Units and line revenue (before tax) per variant and UTC day of placing,
 * for the current tenant's orders that were not cancelled. Refunds are
 * amounts, not lines, so they are not attributed to variants.
 */
final readonly class VariantSales
{
    public function __construct(
        private ConnectionInterface $db,
        private TenantContext $tenant,
    ) {}

    /**
     * @return list<VariantSalesRow>
     */
    public function byDay(CarbonImmutable $from, CarbonImmutable $until): array
    {
        $day = "to_char(orders.placed_at AT TIME ZONE 'UTC', 'YYYY-MM-DD')";

        $rows = $this->db->table('order_lines')
            ->join('orders', 'orders.id', '=', 'order_lines.order_id')
            ->where('orders.tenant_id', $this->tenant->id())
            ->where('orders.placed_at', '>=', $from->utc()->format('Y-m-d H:i:s.uP'))
            ->where('orders.placed_at', '<', $until->utc()->format('Y-m-d H:i:s.uP'))
            ->where('orders.status', '<>', OrderStatus::Cancelled->value)
            ->selectRaw($day.' AS day')
            ->addSelect(['orders.currency', 'order_lines.variant_id'])
            // A variant's SKU and name as most recently sold.
            ->selectRaw('(array_agg(order_lines.sku ORDER BY orders.placed_at DESC))[1] AS sku')
            ->selectRaw('(array_agg(order_lines.name ORDER BY orders.placed_at DESC))[1] AS name')
            ->selectRaw('sum(order_lines.quantity) AS units, sum(order_lines.line_total) AS revenue, count(DISTINCT orders.id) AS orders')
            ->groupByRaw($day.', orders.currency, order_lines.variant_id')
            ->get();

        return array_values(array_map(static function (object $row): VariantSalesRow {
            /** @var object{day: string, currency: string, variant_id: string, sku: string, name: string, units: int|string, revenue: int|string, orders: int|string} $row */
            return new VariantSalesRow(
                day: $row->day,
                currency: Currency::from($row->currency),
                variantId: $row->variant_id,
                sku: $row->sku,
                name: $row->name,
                units: (int) $row->units,
                revenue: (int) $row->revenue,
                orders: (int) $row->orders,
            );
        }, $rows->all()));
    }
}
