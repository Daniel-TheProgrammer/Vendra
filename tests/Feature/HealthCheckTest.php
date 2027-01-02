<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Shared\Infrastructure\Health\HealthCheck;
use App\Shared\Infrastructure\Health\Unhealthy;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\CapturesLogRecords;
use Tests\Support\RecordsItsContext;
use Tests\TestCase;

/**
 * Liveness (GET /up) and readiness (GET /health): what Docker and the deploy
 * script ask before sending an instance traffic.
 */
#[Group('database')]
final class HealthCheckTest extends TestCase
{
    use CapturesLogRecords;
    use RefreshDatabase;

    private function makeRedisUnreachable(): void
    {
        // Nothing listens on port 1: the connection is refused at once.
        config(['database.redis.default.host' => '127.0.0.1', 'database.redis.default.port' => 1]);
        Redis::purge('default');
    }

    #[Test]
    public function the_liveness_endpoint_answers_without_dependencies(): void
    {
        $this->makeRedisUnreachable();

        $this->get('/up')->assertOk();
    }

    #[Test]
    public function a_ready_instance_reports_every_component_ok(): void
    {
        $response = $this->getJson('/health')
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('status', 'ok');

        self::assertSame(['database', 'redis', 'queue', 'migrations'], array_keys($response->json('checks')));

        foreach ($response->json('checks') as $name => $check) {
            self::assertSame('ok', $check['status'], $name);
            self::assertIsNumeric($check['duration_ms'], $name);
            self::assertArrayNotHasKey('detail', $check, $name);
        }
    }

    #[Test]
    public function it_reports_degraded_when_redis_is_unreachable(): void
    {
        $this->captureLogRecords();
        $this->makeRedisUnreachable();

        $this->getJson('/health')
            ->assertServiceUnavailable()
            ->assertJsonPath('status', 'degraded')
            ->assertJsonPath('checks.redis.status', 'failed')
            // Why is for the log: the reason may name hosts or credentials.
            ->assertJsonPath('checks.redis.detail', 'unreachable')
            ->assertJsonPath('checks.database.status', 'ok')
            ->assertJsonPath('checks.migrations.status', 'ok');

        self::assertSame('redis', $this->logged('health.check_failed')[0]['check']);
        self::assertTrue($this->logged->hasErrorThatContains('health.check_failed'));
    }

    #[Test]
    public function it_reports_degraded_when_the_oldest_waiting_job_is_past_the_threshold(): void
    {
        config(['queue.default' => 'database', 'observability.health.queue_lag_seconds' => 300]);
        $this->travelTo('2026-11-30T09:00:00Z');
        Queue::push(new RecordsItsContext);

        $this->travel(300)->seconds();
        $this->getJson('/health')->assertOk()->assertJsonPath('checks.queue.status', 'ok');

        $this->travel(1)->seconds();
        $this->getJson('/health')
            ->assertServiceUnavailable()
            ->assertJsonPath('checks.queue.status', 'failed')
            ->assertJsonPath('checks.queue.detail', 'The oldest job on "default" has waited 301 s (limit 300 s).');
    }

    #[Test]
    public function it_reports_degraded_while_migrations_are_pending(): void
    {
        $this->app->make(Migrator::class)->path(base_path('tests/Fixtures/pending-migration'));

        $this->getJson('/health')
            ->assertServiceUnavailable()
            ->assertJsonPath('checks.migrations.status', 'failed')
            ->assertJsonPath('checks.migrations.detail', '1 pending.');
    }

    #[Test]
    public function a_module_contributes_the_checks_for_what_it_owns(): void
    {
        $this->app->bind('test.health-check', static fn (): HealthCheck => new class implements HealthCheck
        {
            public function name(): string
            {
                return 'payments-gateway';
            }

            public function check(): void
            {
                throw new Unhealthy('In maintenance.');
            }
        });
        $this->app->tag('test.health-check', HealthCheck::TAG);

        $this->getJson('/health')
            ->assertServiceUnavailable()
            ->assertJsonPath('checks.payments-gateway.detail', 'In maintenance.')
            ->assertJsonPath('checks.database.status', 'ok');
    }
}
