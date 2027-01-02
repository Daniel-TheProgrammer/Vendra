<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Application\Queries;

use App\Modules\Ledger\Application\Postings\OrderPostings;
use App\Shared\Domain\Money\Currency;
use App\Shared\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;

/**
 * What was posted to accounts of the current tenant in a period, by account
 * and currency: the source of truth that reports are built from and checked
 * against. Days are UTC calendar days of the entry's posted_at.
 */
final readonly class LedgerMovements
{
    public function __construct(
        private ConnectionInterface $db,
        private TenantContext $tenant,
    ) {}

    /**
     * Per UTC day, account and currency.
     *
     * @param  list<string>  $codes
     * @return list<AccountMovementRow>
     */
    public function byDay(array $codes, CarbonImmutable $from, CarbonImmutable $until): array
    {
        $rows = $this->query($codes, $from, $until)
            ->selectRaw("to_char(journal_entries.posted_at AT TIME ZONE 'UTC', 'YYYY-MM-DD') AS day")
            ->groupByRaw("to_char(journal_entries.posted_at AT TIME ZONE 'UTC', 'YYYY-MM-DD')")
            ->orderBy('day')
            ->get();

        return array_values(array_map($this->row(...), $rows->all()));
    }

    /**
     * Over the whole period, per account and currency.
     *
     * @param  list<string>  $codes
     * @return list<AccountMovementRow>
     */
    public function totals(array $codes, CarbonImmutable $from, CarbonImmutable $until): array
    {
        $rows = $this->query($codes, $from, $until)->selectRaw('NULL AS day')->get();

        return array_values(array_map($this->row(...), $rows->all()));
    }

    /**
     * @param  list<string>  $codes
     */
    private function query(array $codes, CarbonImmutable $from, CarbonImmutable $until): Builder
    {
        return $this->db->table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.entry_id')
            ->join('ledger_accounts', 'ledger_accounts.id', '=', 'journal_lines.account_id')
            // Row-level security scopes this too; the filter keeps the query
            // correct and lets it use the (tenant_id, posted_at) index.
            ->where('journal_entries.tenant_id', $this->tenant->id())
            ->whereIn('ledger_accounts.code', $codes)
            ->where('journal_entries.posted_at', '>=', $from->utc()->format('Y-m-d H:i:s.uP'))
            ->where('journal_entries.posted_at', '<', $until->utc()->format('Y-m-d H:i:s.uP'))
            ->select(['ledger_accounts.code', 'journal_lines.currency'])
            ->selectRaw('sum(journal_lines.debit) AS debit, sum(journal_lines.credit) AS credit')
            // Orders whose sale was booked: the original "placed" entries.
            ->selectRaw(
                'count(DISTINCT journal_entries.id) FILTER (WHERE journal_entries.reference_type = ? AND journal_entries.reverses_entry_id IS NULL AND journal_lines.credit > 0) AS sales_entries',
                [OrderPostings::REFERENCE_TYPE],
            )
            ->groupBy('ledger_accounts.code', 'journal_lines.currency');
    }

    private function row(object $row): AccountMovementRow
    {
        /** @var object{day: string|null, code: string, currency: string, debit: int|string, credit: int|string, sales_entries: int|string} $row */
        return new AccountMovementRow(
            day: $row->day,
            code: $row->code,
            currency: Currency::from($row->currency),
            debit: (int) $row->debit,
            credit: (int) $row->credit,
            salesEntries: (int) $row->sales_entries,
        );
    }
}
