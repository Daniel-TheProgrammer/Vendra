<?php

declare(strict_types=1);

namespace App\Modules\Search\Application\Engine;

use App\Modules\Search\Domain\SearchUnavailable;

/**
 * The search engine, behind a port. Index names are logical ("products");
 * the engine maps them to its own, prefixed names. Writes may be applied
 * asynchronously, but in the order they were made.
 */
interface SearchEngine
{
    /**
     * Adds documents, replacing any with the same id. Each carries an "id"
     * and a "tenant_id".
     *
     * @param  list<array<string, mixed>>  $documents
     *
     * @throws SearchUnavailable
     */
    public function upsert(string $index, array $documents): void;

    /**
     * @param  list<string>  $ids
     *
     * @throws SearchUnavailable
     */
    public function delete(string $index, array $ids): void;

    /**
     * Removes the tenant's documents last written before the given instant
     * (Unix milliseconds): whatever a full rebuild did not write again no
     * longer exists.
     *
     * @throws SearchUnavailable
     */
    public function deleteIndexedBefore(string $index, string $tenantId, int $indexedAtMs): void;

    /**
     * @throws SearchUnavailable
     */
    public function search(string $index, SearchRequest $request): SearchResult;

    /**
     * Creates the index if needed and applies its settings.
     *
     * @param  array<string, mixed>  $settings
     *
     * @throws SearchUnavailable
     */
    public function configure(string $index, array $settings): void;

    /**
     * Waits until every write this instance made has been applied, and fails
     * if one was rejected.
     *
     * @throws SearchUnavailable
     */
    public function wait(): void;
}
