<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Application\Queries;

use App\Modules\Ledger\Application\Queries\LedgerMovements;
use App\Modules\Ledger\Domain\ChartOfAccounts;
use App\Modules\Reporting\Application\Cache\ReportCache;
use App\Modules\Reporting\Domain\ReportPeriod;
use App\Shared\Tenancy\TenantContext;

/**
 * The money of a period, per currency, read straight from the ledger: what
 * was sold, refunded, collected in tax, paid in fees and received.
 */
final readonly class LedgerSummary
{
    public const NAME = 'ledger_summary';

    private const LINES = [
        'revenue_minor' => [ChartOfAccounts::SALES_REVENUE, 'credit'],
        'refunds_minor' => [ChartOfAccounts::REFUNDS, 'debit'],
        'tax_minor' => [ChartOfAccounts::TAX_PAYABLE, 'credit'],
        'fees_minor' => [ChartOfAccounts::PAYMENT_FEES, 'debit'],
        'cash_minor' => [ChartOfAccounts::CASH_CLEARING, 'debit'],
        'receivable_minor' => [ChartOfAccounts::ACCOUNTS_RECEIVABLE, 'debit'],
        'customer_credits_minor' => [ChartOfAccounts::CUSTOMER_CREDITS, 'credit'],
    ];

    public function __construct(
        private LedgerMovements $ledger,
        private TenantContext $tenant,
        private ReportCache $cache,
    ) {}

    /**
     * Each figure is the account's net movement in the period, on its normal
     * side: revenue and tax grow with credits, cash and fees with debits.
     * net_revenue_minor is revenue less refunds.
     *
     * @return list<array<string, int|string>>
     */
    public function __invoke(ReportPeriod $period): array
    {
        $tenantId = $this->tenant->id();

        return $this->cache->remember($tenantId, self::NAME, $period->toArray(), function () use ($period): array {
            $codes = array_values(array_unique(array_column(self::LINES, 0)));
            $byCurrency = [];

            foreach ($this->ledger->totals($codes, $period->from, $period->until()) as $movement) {
                $currency = $movement->currency->value;
                $byCurrency[$currency] ??= array_fill_keys(array_keys(self::LINES), 0);

                foreach (self::LINES as $field => [$code, $side]) {
                    if ($code === $movement->code) {
                        $byCurrency[$currency][$field] = $side === 'credit' ? $movement->netCredit() : $movement->netDebit();
                    }
                }
            }

            ksort($byCurrency);
            $summary = [];

            foreach ($byCurrency as $currency => $figures) {
                $summary[] = ['currency' => $currency, ...$figures, 'net_revenue_minor' => $figures['revenue_minor'] - $figures['refunds_minor']];
            }

            return $summary;
        });
    }
}
