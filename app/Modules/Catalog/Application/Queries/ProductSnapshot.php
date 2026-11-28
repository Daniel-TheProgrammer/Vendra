<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Application\Queries;

use App\Modules\Catalog\Domain\ProductStatus;
use App\Shared\Domain\Money\Currency;
use Carbon\CarbonImmutable;

/**
 * A product as other modules may see it (search indexing, reporting),
 * without its persistence model.
 */
final readonly class ProductSnapshot
{
    /**
     * @param  list<VariantSnapshot>  $variants
     */
    public function __construct(
        public string $id,
        public string $name,
        public ?string $description,
        public ProductStatus $status,
        public int $version,
        public array $variants,
        public CarbonImmutable $updatedAt,
    ) {}

    /**
     * @return list<Currency> every currency any variant has a price in
     */
    public function currencies(): array
    {
        $currencies = [];

        foreach ($this->variants as $variant) {
            foreach ($variant->currencies as $currency) {
                $currencies[$currency->value] = $currency;
            }
        }

        ksort($currencies);

        return array_values($currencies);
    }
}
