<?php

declare(strict_types=1);

namespace App\Modules\Search\Application\Indexing;

use App\Modules\Orders\Application\Queries\OrderSnapshot;
use App\Modules\Orders\Application\Queries\OrderSnapshots;

final readonly class OrderIndexer implements Indexer
{
    public const INDEX = 'orders';

    public function __construct(
        private OrderSnapshots $orders,
    ) {}

    public function index(): string
    {
        return self::INDEX;
    }

    public function document(string $tenantId, string $id, int $indexedAtMs): ?array
    {
        $order = $this->orders->find($id);

        return $order instanceof OrderSnapshot ? $this->toDocument($tenantId, $order, $indexedAtMs) : null;
    }

    public function documentsAfter(string $tenantId, ?string $afterId, int $limit, int $indexedAtMs): array
    {
        return array_map(
            fn (OrderSnapshot $order): array => $this->toDocument($tenantId, $order, $indexedAtMs),
            $this->orders->after($afterId, $limit),
        );
    }

    public function retrievable(): array
    {
        return ['id', 'number', 'status', 'currency', 'total', 'customer_email', 'customer_name', 'skus', 'version', 'placed_at'];
    }

    /**
     * @return array<string, mixed>
     */
    private function toDocument(string $tenantId, OrderSnapshot $order, int $indexedAtMs): array
    {
        $skus = array_column($order->lines, 'sku');
        $names = array_column($order->lines, 'name');

        return [
            'id' => $order->id,
            'tenant_id' => $tenantId,
            'number' => $order->number,
            // The number as text, so "1042" is found as a word.
            'reference' => (string) $order->number,
            'status' => $order->status->value,
            'currency' => $order->total->currency->value,
            'total' => $order->total->toDecimal(),
            'total_minor' => $order->total->amount,
            'customer_email' => $order->customerEmail,
            'customer_name' => $order->customerName,
            'skus' => array_values(array_unique($skus)),
            'line_names' => array_values(array_unique($names)),
            'version' => $order->version,
            'placed_at' => $order->placedAt->getTimestamp(),
            'indexed_at' => $indexedAtMs,
        ];
    }
}
