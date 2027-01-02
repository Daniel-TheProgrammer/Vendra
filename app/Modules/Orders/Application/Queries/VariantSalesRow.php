<?php

declare(strict_types=1);

namespace App\Modules\Orders\Application\Queries;

use App\Shared\Domain\Money\Currency;

final readonly class VariantSalesRow
{
    public function __construct(
        public string $day,
        public Currency $currency,
        public string $variantId,
        public string $sku,
        public string $name,
        public int $units,
        /** Line totals in minor units, before tax. */
        public int $revenue,
        public int $orders,
    ) {}
}
