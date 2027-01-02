<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Application\ReadModels;

use App\Modules\Ledger\Application\Queries\AccountMovementRow;
use App\Modules\Ledger\Application\Queries\LedgerMovements;
use App\Modules\Ledger\Domain\ChartOfAccounts;
use App\Modules\Orders\Application\Queries\VariantSales;
use App\Modules\Reporting\Application\Cache\ReportCache;
use App\Shared\Application\Clock\Clock;
use App\Shared\Application\Transaction\TransactionRunner;
use App\Shared\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;

/**
 * Rewrites daily_sales and product_sales_daily for a range of UTC days of
 * the current tenant, from the ledger and the orders.
 *
 * A refresh recomputes whole days and replaces them, so it is idempotent,
 * order-tolerant and self-correcting: running it for a day always leaves
 * that day equal to its sources, whatever ran before.
 */
final readonly class SalesReadModels
{
    /** Longest range one refresh covers; longer ones are split. */
    private const CHUNK_DAYS = 31;

    public function __construct(
        private LedgerMovements $ledger,
        private VariantSales $variantSales,
        private TransactionRunner $transaction,
        private ConnectionInterface $db,
        private TenantContext $tenant,
        private Clock $clock,
        private ReportCache $cache,
    ) {}

    /**
     * @param  CarbonImmutable  $firstDay  inclusive (its UTC date)
     * @param  CarbonImmutable  $lastDay  inclusive (its UTC date)
     * @return int days refreshed
     */
    public function refresh(CarbonImmutable $firstDay, CarbonImmutable $lastDay): int
    {
        $from = $firstDay->utc()->startOfDay();
        $last = $lastDay->utc()->startOfDay();
        $days = 0;

        for ($start = $from; $start->lessThanOrEqualTo($last); $start = $start->addDays(self::CHUNK_DAYS)) {
            $until = $start->addDays(self::CHUNK_DAYS)->min($last->addDay());
            $this->transaction->run(fn () => $this->rewrite($start, $until));
            $days += (int) $start->diffInDays($until);
        }

        $this->cache->bust($this->tenant->id());

        return $days;
    }

    private function rewrite(CarbonImmutable $from, CarbonImmutable $until): void
    {
        $tenantId = $this->tenant->id();
        $now = $this->clock->now()->utc()->format('Y-m-d H:i:s.uP');
        $range = [$from->toDateString(), $until->subDay()->toDateString()];

        // One rewrite per tenant at a time, whoever runs it (an event's job,
        // the nightly rebuild): two would both delete, then both insert the
        // same days. Held until this transaction ends.
        $this->db->select('SELECT pg_advisory_xact_lock(hashtext(?))', ['sales-read-models:'.$tenantId]);

        $this->db->table('daily_sales')->where('tenant_id', $tenantId)->whereBetween('date', $range)->delete();
        $this->db->table('product_sales_daily')->where('tenant_id', $tenantId)->whereBetween('date', $range)->delete();

        $this->insert('daily_sales', $this->dailySales($tenantId, $from, $until, $now));
        $this->insert('product_sales_daily', $this->productSales($tenantId, $from, $until, $now));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function dailySales(string $tenantId, CarbonImmutable $from, CarbonImmutable $until, string $now): array
    {
        /** @var array<string, array{gross: int, cancelled: int, refunds: int, orders: int}> $days */
        $days = [];

        foreach ($this->ledger->byDay([ChartOfAccounts::SALES_REVENUE, ChartOfAccounts::REFUNDS], $from, $until) as $movement) {
            $key = $movement->day.'|'.$movement->currency->value;
            $days[$key] ??= ['gross' => 0, 'cancelled' => 0, 'refunds' => 0, 'orders' => 0];
            $days[$key] = $this->accumulate($days[$key], $movement);
        }

        $rows = [];

        foreach ($days as $key => $day) {
            [$date, $currency] = explode('|', $key);
            $rows[] = [
                'tenant_id' => $tenantId,
                'date' => $date,
                'currency' => $currency,
                'orders_count' => $day['orders'],
                'gross_minor' => $day['gross'],
                'cancelled_minor' => $day['cancelled'],
                'refunds_minor' => $day['refunds'],
                'net_minor' => $day['gross'] - $day['cancelled'] - $day['refunds'],
                'refreshed_at' => $now,
            ];
        }

        return $rows;
    }

    /**
     * Sales Revenue is credited when an order is placed and debited when the
     * sale is reversed; Refunds is debited when money goes back.
     *
     * @param  array{gross: int, cancelled: int, refunds: int, orders: int}  $day
     * @return array{gross: int, cancelled: int, refunds: int, orders: int}
     */
    private function accumulate(array $day, AccountMovementRow $movement): array
    {
        if ($movement->code === ChartOfAccounts::SALES_REVENUE) {
            $day['gross'] += $movement->credit;
            $day['cancelled'] += $movement->debit;
            $day['orders'] += $movement->salesEntries;
        } else {
            $day['refunds'] += $movement->netDebit();
        }

        return $day;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function productSales(string $tenantId, CarbonImmutable $from, CarbonImmutable $until, string $now): array
    {
        $rows = [];

        foreach ($this->variantSales->byDay($from, $until) as $sale) {
            $rows[] = [
                'tenant_id' => $tenantId,
                'date' => $sale->day,
                'currency' => $sale->currency->value,
                'variant_id' => $sale->variantId,
                'sku' => $sale->sku,
                'name' => $sale->name,
                'orders_count' => $sale->orders,
                'units' => $sale->units,
                'revenue_minor' => $sale->revenue,
                'refreshed_at' => $now,
            ];
        }

        return $rows;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function insert(string $table, array $rows): void
    {
        foreach (array_chunk($rows, 1000) as $chunk) {
            $this->db->table($table)->insert($chunk);
        }
    }
}
