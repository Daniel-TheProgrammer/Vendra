<?php

declare(strict_types=1);

namespace App\Modules\Search\Application\Indexing;

use InvalidArgumentException;

/**
 * Every index Vendra keeps, by name.
 */
final readonly class Indexers
{
    /** @var array<string, Indexer> */
    private array $indexers;

    public function __construct(ProductIndexer $products, OrderIndexer $orders)
    {
        $this->indexers = [
            $products->index() => $products,
            $orders->index() => $orders,
        ];
    }

    public function get(string $index): Indexer
    {
        return $this->indexers[$index] ?? throw new InvalidArgumentException(sprintf('There is no "%s" index; known: %s.', $index, implode(', ', $this->names())));
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return array_keys($this->indexers);
    }
}
