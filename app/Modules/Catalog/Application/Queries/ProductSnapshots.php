<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Application\Queries;

use App\Modules\Catalog\Infrastructure\Models\Product;
use App\Modules\Catalog\Infrastructure\Models\ProductVariant;
use App\Modules\Catalog\Infrastructure\Models\VariantPrice;
use Illuminate\Database\Eloquent\Builder;
use LogicException;

/**
 * Products of the current tenant as snapshots, one at a time or in id
 * order for a full pass (search:rebuild).
 */
final readonly class ProductSnapshots
{
    public function find(string $productId): ?ProductSnapshot
    {
        $product = $this->query()->whereKey($productId)->first();

        return $product instanceof Product ? $this->snapshot($product) : null;
    }

    /**
     * Keyset pagination: the products after $afterId, in id order.
     *
     * @return list<ProductSnapshot>
     */
    public function after(?string $afterId, int $limit): array
    {
        return array_values($this->query()
            ->when($afterId !== null, static fn (Builder $query) => $query->where('id', '>', $afterId))
            ->orderBy('id')
            ->limit($limit)
            ->get()
            ->map($this->snapshot(...))
            ->all());
    }

    /**
     * @return Builder<Product>
     */
    private function query(): Builder
    {
        return Product::query()->with('variants.prices');
    }

    private function snapshot(Product $product): ProductSnapshot
    {
        return new ProductSnapshot(
            id: $product->id,
            name: $product->name,
            description: $product->description,
            status: $product->status,
            version: $product->version,
            variants: array_values($product->variants->map(static fn (ProductVariant $variant): VariantSnapshot => new VariantSnapshot(
                id: $variant->id,
                sku: $variant->sku,
                name: $variant->name,
                options: $variant->options,
                currencies: array_values($variant->prices
                    ->unique(static fn (VariantPrice $price): string => $price->currency->value)
                    ->map(static fn (VariantPrice $price) => $price->currency)
                    ->all()),
            ))->all()),
            updatedAt: $product->updated_at ?? $product->created_at ?? throw new LogicException('A stored product has timestamps.'),
        );
    }
}
