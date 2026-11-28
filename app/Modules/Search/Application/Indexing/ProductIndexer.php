<?php

declare(strict_types=1);

namespace App\Modules\Search\Application\Indexing;

use App\Modules\Catalog\Application\Queries\ProductSnapshot;
use App\Modules\Catalog\Application\Queries\ProductSnapshots;
use App\Modules\Catalog\Application\Queries\VariantSnapshot;
use App\Shared\Domain\Money\Currency;

final readonly class ProductIndexer implements Indexer
{
    public const INDEX = 'products';

    private const DESCRIPTION_LIMIT = 2000;

    public function __construct(
        private ProductSnapshots $products,
    ) {}

    public function index(): string
    {
        return self::INDEX;
    }

    public function document(string $tenantId, string $id, int $indexedAtMs): ?array
    {
        $product = $this->products->find($id);

        return $product instanceof ProductSnapshot ? $this->toDocument($tenantId, $product, $indexedAtMs) : null;
    }

    public function documentsAfter(string $tenantId, ?string $afterId, int $limit, int $indexedAtMs): array
    {
        return array_map(
            fn (ProductSnapshot $product): array => $this->toDocument($tenantId, $product, $indexedAtMs),
            $this->products->after($afterId, $limit),
        );
    }

    public function retrievable(): array
    {
        return ['id', 'name', 'status', 'skus', 'variant_names', 'currencies', 'version', 'updated_at'];
    }

    /**
     * @return array<string, mixed>
     */
    private function toDocument(string $tenantId, ProductSnapshot $product, int $indexedAtMs): array
    {
        $options = [];

        foreach ($product->variants as $variant) {
            foreach ($variant->options as $value) {
                $options[$value] = true;
            }
        }

        return [
            'id' => $product->id,
            'tenant_id' => $tenantId,
            'name' => $product->name,
            'description' => $product->description === null ? null : mb_substr($product->description, 0, self::DESCRIPTION_LIMIT),
            'status' => $product->status->value,
            'skus' => array_map(static fn (VariantSnapshot $variant): string => $variant->sku, $product->variants),
            'variant_names' => array_values(array_filter(array_map(static fn (VariantSnapshot $variant): ?string => $variant->name, $product->variants))),
            'option_values' => array_map(strval(...), array_keys($options)),
            'currencies' => array_map(static fn (Currency $currency): string => $currency->value, $product->currencies()),
            'version' => $product->version,
            'updated_at' => $product->updatedAt->getTimestamp(),
            'indexed_at' => $indexedAtMs,
        ];
    }
}
