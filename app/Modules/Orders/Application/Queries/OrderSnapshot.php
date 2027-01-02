<?php

declare(strict_types=1);

namespace App\Modules\Orders\Application\Queries;

use App\Modules\Orders\Domain\OrderStatus;
use App\Shared\Domain\Money\Money;
use Carbon\CarbonImmutable;

/**
 * An order with its customer and lines, for modules that index or report on
 * it, without exposing the order's persistence model.
 */
final readonly class OrderSnapshot
{
    /**
     * @param  list<array{sku: string, name: string, quantity: int}>  $lines
     */
    public function __construct(
        public string $id,
        public int $number,
        public OrderStatus $status,
        public Money $total,
        public string $customerEmail,
        public ?string $customerName,
        public array $lines,
        public int $version,
        public CarbonImmutable $placedAt,
    ) {}
}
