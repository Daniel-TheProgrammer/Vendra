<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Queue;

/**
 * The queues, one Horizon supervisor each (config/horizon.php), so a flood
 * on one cannot starve another. A job says which it belongs on; anything
 * that does not goes to DEFAULT.
 */
final class QueueName
{
    /** Money and the event backbone: Stripe events, outbox publishing. */
    public const CRITICAL = 'critical';

    /** Search indexing, product imports, mail. */
    public const DEFAULT = 'default';

    /** Deliveries to tenants' endpoints: as slow as the slowest receiver. */
    public const WEBHOOKS = 'webhooks';

    /** Report refreshes and exports: long, heavy on the database. */
    public const REPORTS = 'reports';

    public const ALL = [self::CRITICAL, self::DEFAULT, self::WEBHOOKS, self::REPORTS];

    private function __construct() {}
}
