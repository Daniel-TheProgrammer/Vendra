<?php

declare(strict_types=1);

namespace App\Modules\Orders\Application\Queries;

use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Orders\Infrastructure\Models\OrderLine;
use Illuminate\Database\Eloquent\Builder;

/**
 * Orders of the current tenant as snapshots, one at a time or in id order
 * for a full pass (search:rebuild).
 */
final readonly class OrderSnapshots
{
    public function find(string $orderId): ?OrderSnapshot
    {
        $order = $this->query()->whereKey($orderId)->first();

        return $order instanceof Order ? $this->snapshot($order) : null;
    }

    /**
     * Keyset pagination: the orders after $afterId, in id order.
     *
     * @return list<OrderSnapshot>
     */
    public function after(?string $afterId, int $limit): array
    {
        return array_values($this->query()
            ->when($afterId !== null, static fn (Builder $query) => $query->where('id', '>', $afterId))
            ->orderBy('id')
            ->limit($limit)
            ->get()
            ->map($this->snapshot(...))
            ->all());
    }

    /**
     * @return Builder<Order>
     */
    private function query(): Builder
    {
        return Order::query()->with(['customer', 'lines']);
    }

    private function snapshot(Order $order): OrderSnapshot
    {
        return new OrderSnapshot(
            id: $order->id,
            number: $order->number,
            status: $order->status,
            total: $order->money($order->total),
            customerEmail: $order->customer->email,
            customerName: $order->customer->name,
            lines: array_values($order->lines->map(static fn (OrderLine $line): array => [
                'sku' => $line->sku,
                'name' => $line->name,
                'quantity' => $line->quantity,
            ])->all()),
            version: $order->version,
            placedAt: $order->placed_at,
        );
    }
}
