<?php

declare(strict_types=1);

namespace Tests\Unit\Shared\Infrastructure;

use App\Modules\Payments\Infrastructure\Jobs\ProcessPaymentEvent;
use App\Modules\Payments\Infrastructure\Listeners\ReleasePaymentsOfCancelledOrder;
use App\Modules\Reporting\Infrastructure\Jobs\BuildReportExport;
use App\Modules\Reporting\Infrastructure\Jobs\RefreshSalesReport;
use App\Modules\Webhooks\Infrastructure\Jobs\DeliverWebhook;
use App\Shared\Infrastructure\Outbox\PublishOutbox;
use App\Shared\Infrastructure\Queue\QueueName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use Tests\TestCase;

/**
 * Each queue has its own workers (config/horizon.php); a job on the wrong
 * queue waits behind the wrong work.
 */
final class QueueRoutingTest extends TestCase
{
    /**
     * @return iterable<string, array{object, string}>
     */
    public static function jobs(): iterable
    {
        yield 'Stripe events' => [new ProcessPaymentEvent('evt', 'tenant'), QueueName::CRITICAL];
        yield 'outbox publishing' => [new PublishOutbox, QueueName::CRITICAL];
        yield 'webhook deliveries' => [new DeliverWebhook('delivery', 'tenant'), QueueName::WEBHOOKS];
        yield 'report exports' => [new BuildReportExport('tenant', 'export'), QueueName::REPORTS];
        yield 'report refreshes' => [new RefreshSalesReport('tenant', 'order', '2026-11-30T09:00:00Z'), QueueName::REPORTS];
    }

    #[Test]
    #[DataProvider('jobs')]
    public function a_job_goes_to_its_queue(object $job, string $queue): void
    {
        self::assertSame($queue, $job->queue ?? null);
    }

    #[Test]
    public function the_queued_payment_listener_runs_on_the_critical_queue(): void
    {
        self::assertSame(
            QueueName::CRITICAL,
            (new ReflectionClass(ReleasePaymentsOfCancelledOrder::class))->getDefaultProperties()['queue'],
        );
    }

    #[Test]
    public function every_queue_has_a_supervisor_in_every_environment_and_is_measured(): void
    {
        $supervised = array_merge(...array_values(array_column(config('horizon.defaults'), 'queue')));

        self::assertEqualsCanonicalizing(QueueName::ALL, $supervised);
        self::assertSame(QueueName::ALL, config('observability.queues'));

        foreach (config('horizon.environments') as $environment => $supervisors) {
            self::assertEqualsCanonicalizing(array_keys(config('horizon.defaults')), array_keys($supervisors), $environment);
        }
    }

    #[Test]
    public function no_job_can_outlive_the_time_after_which_redis_hands_it_to_another_worker(): void
    {
        foreach (config('horizon.defaults') as $name => $supervisor) {
            self::assertLessThan(config('queue.connections.redis.retry_after'), $supervisor['timeout'], $name);
        }

        self::assertLessThan(
            config('horizon.defaults.reports.timeout'),
            (new ReflectionClass(BuildReportExport::class))->getDefaultProperties()['timeout'],
        );
    }
}
