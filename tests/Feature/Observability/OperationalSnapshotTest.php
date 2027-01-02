<?php

declare(strict_types=1);

namespace Tests\Feature\Observability;

use App\Modules\Tenancy\Infrastructure\Models\Tenant;
use App\Shared\Infrastructure\Observability\ObservabilityServiceProvider;
use App\Shared\Infrastructure\Observability\OperationalSnapshot;
use App\Shared\Infrastructure\Observability\SnapshotOperationsCommand;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Failed\FailedJobProviderInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Support\AlwaysFails;
use Tests\Support\CapturesLogRecords;
use Tests\Support\RecordsItsContext;
use Tests\TestCase;

/**
 * The levels the dashboards and alerts read: queue depth, failed jobs and
 * the outbox backlog, logged as one line a minute, and the line that counts
 * a job failing for good.
 */
#[Group('database')]
final class OperationalSnapshotTest extends TestCase
{
    use CapturesLogRecords;
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-11-30T09:00:00Z');
        $this->tenant = Tenant::factory()->create();
        $this->captureLogRecords();
    }

    private function outboxMessage(int $recordedSecondsAgo, int $availableInSeconds = 0, bool $published = false, bool $dead = false): void
    {
        $now = CarbonImmutable::now();
        $recorded = $now->subSeconds($recordedSecondsAgo);

        DB::table('outbox_messages')->insert([
            'id' => (string) Str::uuid7(),
            'tenant_id' => $this->tenant->id,
            'event_type' => 'catalog.product_created',
            'payload' => '{}',
            'occurred_at' => $recorded,
            'recorded_at' => $recorded,
            'available_at' => $now->addSeconds($availableInSeconds),
            'published_at' => $published ? $now : null,
            'dead_at' => $dead ? $now : null,
        ]);
    }

    #[Test]
    public function the_outbox_backlog_is_what_is_due_and_how_long_the_oldest_has_waited(): void
    {
        DB::table('outbox_messages')->delete();
        $this->outboxMessage(recordedSecondsAgo: 90);
        $this->outboxMessage(recordedSecondsAgo: 20);
        // Waiting out a backoff, already published, given up on: not lag.
        $this->outboxMessage(recordedSecondsAgo: 600, availableInSeconds: 30);
        $this->outboxMessage(recordedSecondsAgo: 900, published: true);
        $this->outboxMessage(recordedSecondsAgo: 3600, dead: true);

        self::assertSame(
            ['outbox_pending' => 2, 'outbox_lag_seconds' => 90, 'outbox_dead' => 1],
            $this->app->make(OperationalSnapshot::class)->outbox(),
        );
    }

    #[Test]
    public function an_empty_outbox_has_no_lag(): void
    {
        DB::table('outbox_messages')->delete();

        self::assertSame(
            ['outbox_pending' => 0, 'outbox_lag_seconds' => 0, 'outbox_dead' => 0],
            $this->app->make(OperationalSnapshot::class)->outbox(),
        );
    }

    #[Test]
    public function the_depth_of_every_configured_queue_is_measured(): void
    {
        config(['observability.queues' => ['default', 'bulk-exports']]);
        Queue::fake();
        Queue::pushOn('default', new RecordsItsContext);
        Queue::pushOn('bulk-exports', new RecordsItsContext);
        Queue::pushOn('bulk-exports', new RecordsItsContext);

        self::assertSame(
            ['default' => 1, 'bulk-exports' => 2],
            $this->app->make(OperationalSnapshot::class)->queueDepths(),
        );
    }

    #[Test]
    public function a_queues_lag_is_how_long_its_oldest_waiting_job_has_waited(): void
    {
        config(['queue.default' => 'database', 'observability.queues' => ['default', 'webhooks']]);
        Queue::pushOn('default', new RecordsItsContext);
        $this->travel(40)->seconds();
        Queue::pushOn('default', new RecordsItsContext);
        $this->travel(5)->seconds();

        self::assertSame(
            ['default' => 45, 'webhooks' => 0],
            $this->app->make(OperationalSnapshot::class)->queueLags(),
        );
    }

    #[Test]
    public function the_command_logs_one_line_with_every_level(): void
    {
        config(['observability.queues' => ['default']]);
        DB::table('outbox_messages')->delete();
        $this->outboxMessage(recordedSecondsAgo: 45);
        $this->app->make(FailedJobProviderInterface::class)->log('redis', 'default', '{"uuid":"'.Str::uuid().'"}', new RuntimeException('boom'));

        $this->runArtisan('ops:snapshot')->assertSuccessful();

        self::assertSame([[
            'queue_depth_default' => 0,
            'queue_lag_seconds_default' => 0,
            'failed_jobs' => 1,
            'outbox_pending' => 1,
            'outbox_lag_seconds' => 45,
            'outbox_dead' => 0,
        ]], $this->logged(SnapshotOperationsCommand::MESSAGE));
    }

    #[Test]
    public function a_job_that_fails_for_good_is_logged_with_its_queue_and_reason(): void
    {
        try {
            AlwaysFails::dispatch();
            self::fail('The job should have failed.');
        } catch (RuntimeException $failure) {
            self::assertSame(AlwaysFails::REASON, $failure->getMessage());
        }

        self::assertSame(
            [['queue' => 'sync', 'connection' => 'sync', 'reason' => AlwaysFails::REASON]],
            $this->logged(ObservabilityServiceProvider::JOB_FAILED),
        );
        self::assertTrue($this->logged->hasErrorThatContains(ObservabilityServiceProvider::JOB_FAILED));
    }
}
