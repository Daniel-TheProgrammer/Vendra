<?php

declare(strict_types=1);

namespace App\Modules\Search\Application\Indexing;

use App\Modules\Search\Application\Engine\SearchEngine;
use App\Modules\Search\Domain\SearchUnavailable;
use App\Shared\Application\Clock\Clock;
use App\Shared\Tenancy\TenantContext;
use Illuminate\Contracts\Cache\Factory as Cache;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use LogicException;

/**
 * Makes one document match the current state of its entity: writes it, or
 * deletes it if the entity is gone.
 *
 * Events arrive at least once and in any order (ADR 0010), so this never
 * looks at what the event said, only at the state now. Two syncs of the same
 * document could still read in one order and write in the other, leaving
 * the older state indexed; a lock per document makes reading and enqueueing
 * one step, and Meilisearch applies writes in the order they were enqueued.
 */
final readonly class SyncDocument
{
    private const LOCK_SECONDS = 30;

    private const WAIT_SECONDS = 10;

    public function __construct(
        private Indexers $indexers,
        private SearchEngine $engine,
        private TenantContext $tenant,
        private Clock $clock,
        private Cache $cache,
    ) {}

    /**
     * @throws SearchUnavailable
     * @throws LockTimeoutException
     */
    public function __invoke(string $index, string $tenantId, string $id): void
    {
        $indexer = $this->indexers->get($index);

        $this->locks()->lock('search-sync:'.$index.':'.$id, self::LOCK_SECONDS)->block(self::WAIT_SECONDS, function () use ($indexer, $tenantId, $id): void {
            $this->tenant->runAs($tenantId, function () use ($indexer, $tenantId, $id): void {
                $document = $indexer->document($tenantId, $id, (int) $this->clock->now()->getPreciseTimestamp(3));

                if ($document === null) {
                    $this->engine->delete($indexer->index(), [$id]);
                } else {
                    $this->engine->upsert($indexer->index(), [$document]);
                }
            });
        });
    }

    private function locks(): LockProvider
    {
        $store = $this->cache->store()->getStore();

        return $store instanceof LockProvider ? $store : throw new LogicException('Search indexing needs a cache store with atomic locks; configure Redis.');
    }
}
