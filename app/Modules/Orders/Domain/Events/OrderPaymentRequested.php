<?php

declare(strict_types=1);

namespace App\Modules\Orders\Domain\Events;

/**
 * pending → awaiting_payment: a payment for the order was started.
 */
final readonly class OrderPaymentRequested extends OrderEvent
{
    public const NAME = 'orders.payment_requested';

    public function eventName(): string
    {
        return self::NAME;
    }
}
