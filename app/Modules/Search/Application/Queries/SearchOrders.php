<?php

declare(strict_types=1);

namespace App\Modules\Search\Application\Queries;

use App\Modules\Orders\Domain\OrderStatus;
use App\Modules\Search\Application\Engine\Filter;
use App\Modules\Search\Application\Engine\SearchEngine;
use App\Modules\Search\Application\Engine\SearchRequest;
use App\Modules\Search\Application\Engine\SearchResult;
use App\Modules\Search\Application\Indexing\OrderIndexer;
use App\Modules\Search\Domain\SearchUnavailable;
use App\Shared\Domain\Money\Currency;
use App\Shared\Tenancy\TenantContext;
use Carbon\CarbonImmutable;

/**
 * Full-text search over the current tenant's orders, by number, customer
 * and line, with status and currency facets.
 */
final readonly class SearchOrders
{
    public const FACETS = ['status', 'currency'];

    public const SORTS = ['placed_at', 'number', 'total_minor'];

    public function __construct(
        private SearchEngine $engine,
        private OrderIndexer $indexer,
        private TenantContext $tenant,
    ) {}

    /**
     * @param  list<OrderStatus>  $statuses
     * @param  list<Currency>  $currencies
     * @param  list<string>  $sort  rules over SORTS, e.g. "placed_at:desc"
     *
     * @throws SearchUnavailable
     */
    public function __invoke(
        string $query,
        array $statuses = [],
        array $currencies = [],
        ?CarbonImmutable $placedFrom = null,
        ?CarbonImmutable $placedTo = null,
        array $sort = [],
        int $page = 1,
        int $perPage = 20,
    ): SearchResult {
        $filters = [];

        if ($statuses !== []) {
            $filters[] = Filter::in('status', array_map(static fn (OrderStatus $status): string => $status->value, $statuses));
        }

        if ($currencies !== []) {
            $filters[] = Filter::in('currency', array_map(static fn (Currency $currency): string => $currency->value, $currencies));
        }

        if ($placedFrom instanceof CarbonImmutable) {
            $filters[] = Filter::atLeast('placed_at', $placedFrom->getTimestamp());
        }

        if ($placedTo instanceof CarbonImmutable) {
            $filters[] = Filter::lessThan('placed_at', $placedTo->getTimestamp());
        }

        return $this->engine->search($this->indexer->index(), new SearchRequest(
            tenantId: $this->tenant->id(),
            query: $query,
            filters: $filters,
            facets: self::FACETS,
            // Placing order breaks ties within the same second.
            sort: $sort === [] && trim($query) === '' ? ['placed_at:desc', 'number:desc'] : $sort,
            page: $page,
            perPage: $perPage,
            retrieve: $this->indexer->retrievable(),
        ));
    }
}
