<?php

declare(strict_types=1);

namespace App\Modules\Search\Infrastructure\Memory;

use App\Modules\Search\Application\Engine\Filter;
use App\Modules\Search\Application\Engine\SearchEngine;
use App\Modules\Search\Application\Engine\SearchRequest;
use App\Modules\Search\Application\Engine\SearchResult;

/**
 * An in-process engine for the test suite, so that every test that saves a
 * product does not need Meilisearch. It honours the port's contract (tenant
 * scoping, filters, facets, sorting, paging) but matches text literally: a
 * hit contains every query word in one of the searchable attributes. No typo
 * tolerance, no relevance ranking: tests of those run against Meilisearch.
 */
final class InMemorySearchEngine implements SearchEngine
{
    /** @var array<string, array<string, array<string, mixed>>> */
    private array $documents = [];

    /** @var array<string, array<string, mixed>> */
    private array $settings = [];

    public function upsert(string $index, array $documents): void
    {
        foreach ($documents as $document) {
            $id = $document['id'] ?? null;

            if (is_string($id)) {
                $this->documents[$index][$id] = $document;
            }
        }
    }

    public function delete(string $index, array $ids): void
    {
        foreach ($ids as $id) {
            unset($this->documents[$index][$id]);
        }
    }

    public function deleteIndexedBefore(string $index, string $tenantId, int $indexedAtMs): void
    {
        $stale = [Filter::equals('tenant_id', $tenantId), Filter::lessThan('indexed_at', $indexedAtMs)];

        foreach ($this->documents[$index] ?? [] as $id => $document) {
            if ($this->satisfies($document, $stale)) {
                unset($this->documents[$index][$id]);
            }
        }
    }

    public function search(string $index, SearchRequest $request): SearchResult
    {
        $searchable = $this->searchableAttributes($index);
        $words = preg_split('/\s+/', mb_strtolower(trim($request->query)), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        $hits = array_values(array_filter(
            $this->documents[$index] ?? [],
            fn (array $document): bool => $this->satisfies($document, $request->scopedFilters())
                && $this->containsAll($document, $searchable, $words),
        ));

        foreach (array_reverse($request->sort) as $rule) {
            [$field, $direction] = explode(':', $rule);
            usort($hits, static fn (array $a, array $b): int => ($direction === 'asc' ? 1 : -1) * ($a[$field] <=> $b[$field]));
        }

        $facets = [];

        foreach ($request->facets as $facet) {
            $facets[$facet] = [];

            foreach ($hits as $hit) {
                foreach ((array) ($hit[$facet] ?? []) as $value) {
                    $facets[$facet][(string) $value] = ($facets[$facet][(string) $value] ?? 0) + 1;
                }
            }

            ksort($facets[$facet]);
        }

        $page = array_slice($hits, ($request->page - 1) * $request->perPage, $request->perPage);

        return new SearchResult(
            hits: array_map(static fn (array $hit): array => $request->retrieve === ['*'] ? $hit : array_intersect_key($hit, array_flip($request->retrieve)), $page),
            totalHits: count($hits),
            page: $request->page,
            perPage: $request->perPage,
            facets: $facets,
            processingTimeMs: 0,
        );
    }

    public function configure(string $index, array $settings): void
    {
        $this->settings[$index] = $settings;
        $this->documents[$index] ??= [];
    }

    public function wait(): void {}

    /**
     * @return list<array<string, mixed>> every document in the index, for assertions
     */
    public function documents(string $index): array
    {
        return array_values($this->documents[$index] ?? []);
    }

    /**
     * @param  array<string, mixed>  $document
     * @param  list<Filter>  $filters
     */
    private function satisfies(array $document, array $filters): bool
    {
        foreach ($filters as $filter) {
            if (! $filter->matches($document[$filter->field] ?? null)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $document
     * @param  list<string>  $searchable
     * @param  list<string>  $words
     */
    private function containsAll(array $document, array $searchable, array $words): bool
    {
        $text = '';

        foreach ($searchable as $attribute) {
            foreach ((array) ($document[$attribute] ?? []) as $value) {
                $text .= ' '.mb_strtolower(is_scalar($value) ? (string) $value : '');
            }
        }

        foreach ($words as $word) {
            if (! str_contains($text, $word)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<string>
     */
    private function searchableAttributes(string $index): array
    {
        $configured = $this->settings[$index]['searchableAttributes'] ?? config('search.indexes.'.$index.'.settings.searchableAttributes', []);

        return is_array($configured) ? array_values(array_filter($configured, is_string(...))) : [];
    }
}
