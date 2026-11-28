<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Application\Queries;

use App\Shared\Domain\Money\Currency;

final readonly class VariantSnapshot
{
    /**
     * @param  array<string, string>  $options
     * @param  list<Currency>  $currencies
     */
    public function __construct(
        public string $id,
        public string $sku,
        public ?string $name,
        public array $options,
        public array $currencies,
    ) {}
}
