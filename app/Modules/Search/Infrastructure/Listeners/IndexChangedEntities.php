<?php

declare(strict_types=1);

namespace App\Modules\Search\Infrastructure\Listeners;

use App\Modules\Catalog\Domain\Events\ProductEvent;
use App\Modules\Orders\Domain\Events\OrderEvent;
use App\Modules\Search\Application\Indexing\OrderIndexer;
use App\Modules\Search\Application\Indexing\ProductIndexer;
use App\Modules\Search\Infrastructure\Jobs\SyncSearchDocument;

/**
 * Product and order events, from the outbox relay (ADR 0010), queue a sync of
 * the entity's document. The sync reads the state itself, so which event it
 * was does not matter, nor in what order they come.
 */
final readonly class IndexChangedEntities
{
    public function handle(ProductEvent|OrderEvent $event): void
    {
        [$index, $id] = $event instanceof ProductEvent
            ? [ProductIndexer::INDEX, $event->productId]
            : [OrderIndexer::INDEX, $event->orderId];

        SyncSearchDocument::dispatch($index, $event->tenantId, $id)->afterCommit();
    }
}
