<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Application\Queries;

use App\Modules\Catalog\Infrastructure\Models\ProductVariant;
use App\Modules\Catalog\Infrastructure\Models\StockMovement;
use App\Shared\Application\Query\CursorPage;
use App\Shared\Application\Query\Sort;
use App\Shared\Domain\Exception\EntityNotFound;
use Illuminate\Contracts\Pagination\CursorPaginator;

/**
 * Newest first. Backed by the (variant_id, id) index.
 */
final readonly class ListStockMovements
{
    public const MAX_PER_PAGE = 100;

    public const SORTABLE = ['created_at'];

    /**
     * @return CursorPaginator<int, StockMovement>
     */
    public function __invoke(string $variantId, int $perPage = 50, ?string $cursor = null, ?Sort $sort = null): CursorPaginator
    {
        if (! ProductVariant::query()->whereKey($variantId)->exists()) {
            throw EntityNotFound::withId('Variant', $variantId);
        }

        $query = StockMovement::query()
            ->where('variant_id', $variantId);

        return CursorPage::of(($sort ?? $this->defaultSort())->applyTo($query), $perPage, self::MAX_PER_PAGE, $cursor);
    }

    private function defaultSort(): Sort
    {
        return Sort::parse('-created_at', self::SORTABLE);
    }
}
