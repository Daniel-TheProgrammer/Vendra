<?php

declare(strict_types=1);

namespace App\Modules\Search\Application\Indexing;

/**
 * Builds one index's documents from the current state of the module that
 * owns the data. Runs inside the tenant's context.
 */
interface Indexer
{
    /**
     * The logical index name, a key of config('search.indexes').
     */
    public function index(): string;

    /**
     * The document for one entity, or null when it no longer exists.
     *
     * @return array<string, mixed>|null
     */
    public function document(string $tenantId, string $id, int $indexedAtMs): ?array;

    /**
     * The documents of the entities after $afterId, in id order.
     *
     * @return list<array<string, mixed>>
     */
    public function documentsAfter(string $tenantId, ?string $afterId, int $limit, int $indexedAtMs): array;

    /**
     * Attributes a search returns: the document without its bookkeeping.
     *
     * @return list<string>
     */
    public function retrievable(): array;
}
