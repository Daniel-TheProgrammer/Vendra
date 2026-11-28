<?php

declare(strict_types=1);

namespace App\Modules\Search\Application\Engine;

use InvalidArgumentException;

/**
 * A query against one index, always on behalf of one tenant.
 *
 * The tenant is not a filter a caller may forget: it is a required part of
 * every request, and every engine restricts the search to it before anything
 * else (ADR 0011).
 */
final readonly class SearchRequest
{
    /**
     * @param  list<Filter>  $filters  further conditions, all of which must hold
     * @param  list<string>  $facets  attributes to count the values of
     * @param  list<string>  $sort  "attribute:asc" or "attribute:desc"; none ranks by relevance
     * @param  list<string>  $retrieve  attributes returned for each hit
     */
    public function __construct(
        public string $tenantId,
        public string $query,
        public array $filters = [],
        public array $facets = [],
        public array $sort = [],
        public int $page = 1,
        public int $perPage = 20,
        public array $retrieve = ['*'],
    ) {
        if ($tenantId === '') {
            throw new InvalidArgumentException('A search runs for a tenant.');
        }

        if ($page < 1 || $perPage < 1) {
            throw new InvalidArgumentException('Pages start at 1 and hold at least one hit.');
        }

        foreach ($sort as $rule) {
            if (preg_match('/^[a-z][a-z0-9_]*:(asc|desc)$/', $rule) !== 1) {
                throw new InvalidArgumentException(sprintf('"%s" is not a sort rule.', $rule));
            }
        }
    }

    /**
     * The tenant condition first, then the others.
     *
     * @return non-empty-list<Filter>
     */
    public function scopedFilters(): array
    {
        return [Filter::equals('tenant_id', $this->tenantId), ...$this->filters];
    }
}
