<?php

declare(strict_types=1);

namespace App\Modules\Search\Application\Indexing;

use App\Modules\Search\Application\Engine\SearchEngine;
use App\Modules\Search\Domain\SearchUnavailable;
use App\Shared\Application\Clock\Clock;
use App\Shared\Tenancy\TenantContext;
use Illuminate\Contracts\Config\Repository as Config;

/**
 * Writes every document of one tenant in one index again, from the current
 * state, then removes the tenant's documents the pass did not write: those
 * of entities that no longer exist.
 *
 * Search keeps working throughout: documents are replaced in place, never
 * dropped first. Event-driven syncs may run meanwhile; what they write is
 * newer than the pass's start, so the sweep keeps it.
 */
final readonly class RebuildIndex
{
    public function __construct(
        private Indexers $indexers,
        private SearchEngine $engine,
        private TenantContext $tenant,
        private Clock $clock,
        private Config $config,
    ) {}

    /**
     * @return int the number of documents written
     *
     * @throws SearchUnavailable
     */
    public function __invoke(string $index, string $tenantId): int
    {
        $indexer = $this->indexers->get($index);
        $batch = max(1, $this->config->integer('search.batch_size', 500));
        $startedAt = (int) $this->clock->now()->getPreciseTimestamp(3);

        $written = $this->tenant->runAs($tenantId, function () use ($indexer, $tenantId, $batch, $startedAt): int {
            $written = 0;
            $afterId = null;

            do {
                $documents = $indexer->documentsAfter($tenantId, $afterId, $batch, $startedAt);
                $this->engine->upsert($indexer->index(), $documents);
                $written += count($documents);
                $last = $documents === [] ? null : $documents[array_key_last($documents)]['id'];
                $afterId = is_string($last) ? $last : null;
            } while (count($documents) === $batch && $afterId !== null);

            return $written;
        });

        $this->engine->deleteIndexedBefore($indexer->index(), $tenantId, $startedAt);

        return $written;
    }
}
