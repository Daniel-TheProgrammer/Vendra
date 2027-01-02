<?php

declare(strict_types=1);

namespace App\Modules\Search\Application\Queries;

use App\Modules\Catalog\Domain\ProductStatus;
use App\Modules\Search\Application\Engine\Filter;
use App\Modules\Search\Application\Engine\SearchEngine;
use App\Modules\Search\Application\Engine\SearchRequest;
use App\Modules\Search\Application\Engine\SearchResult;
use App\Modules\Search\Application\Indexing\ProductIndexer;
use App\Modules\Search\Domain\SearchUnavailable;
use App\Shared\Domain\Money\Currency;
use App\Shared\Tenancy\TenantContext;

/**
 * Full-text search over the current tenant's products, by name, SKU,
 * variant and description, with status and currency facets.
 */
final readonly class SearchProducts
{
    public const FACETS = ['status', 'currencies'];

    public const SORTS = ['name', 'updated_at'];

    public function __construct(
        private SearchEngine $engine,
        private ProductIndexer $indexer,
        private TenantContext $tenant,
    ) {}

    /**
     * @param  list<ProductStatus>  $statuses
     * @param  list<Currency>  $currencies  products with a price in any of them
     * @param  list<string>  $sort  rules over SORTS, e.g. "name:asc"
     *
     * @throws SearchUnavailable
     */
    public function __invoke(string $query, array $statuses = [], array $currencies = [], array $sort = [], int $page = 1, int $perPage = 20): SearchResult
    {
        $filters = [];

        if ($statuses !== []) {
            $filters[] = Filter::in('status', array_map(static fn (ProductStatus $status): string => $status->value, $statuses));
        }

        if ($currencies !== []) {
            $filters[] = Filter::in('currencies', array_map(static fn (Currency $currency): string => $currency->value, $currencies));
        }

        return $this->engine->search($this->indexer->index(), new SearchRequest(
            tenantId: $this->tenant->id(),
            query: $query,
            filters: $filters,
            facets: self::FACETS,
            sort: $sort,
            page: $page,
            perPage: $perPage,
            retrieve: $this->indexer->retrievable(),
        ));
    }
}
