<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Application\Queries;

use App\Shared\Domain\Money\Currency;

/**
 * Debits and credits posted to one account, in one currency, on one UTC day
 * (or over a whole period, when $day is null).
 */
final readonly class AccountMovementRow
{
    public function __construct(
        public ?string $day,
        public string $code,
        public Currency $currency,
        public int $debit,
        public int $credit,
        /** Original (not reversing) order entries crediting the account. */
        public int $salesEntries,
    ) {}

    /**
     * Credits minus debits: how much a revenue or liability account grew.
     */
    public function netCredit(): int
    {
        return $this->credit - $this->debit;
    }

    /**
     * Debits minus credits: how much an asset or expense account grew.
     */
    public function netDebit(): int
    {
        return $this->debit - $this->credit;
    }
}
