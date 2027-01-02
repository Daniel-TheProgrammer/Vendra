<?php

declare(strict_types=1);

namespace App\Modules\Search\Application\Engine;

final readonly class SearchResult
{
    /**
     * @param  list<array<string, mixed>>  $hits
     * @param  array<string, array<string, int>>  $facets  value counts per facet attribute
     */
    public function __construct(
        public array $hits,
        public int $totalHits,
        public int $page,
        public int $perPage,
        public array $facets,
        public int $processingTimeMs,
    ) {}

    public function totalPages(): int
    {
        return (int) ceil($this->totalHits / $this->perPage);
    }
}
