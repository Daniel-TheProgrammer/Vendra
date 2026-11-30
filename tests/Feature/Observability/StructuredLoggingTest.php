<?php

declare(strict_types=1);

namespace Tests\Feature\Observability;

use App\Modules\Tenancy\Infrastructure\Models\Tenant;
use App\Shared\Infrastructure\Logging\AddRoute;
use App\Shared\Infrastructure\Logging\JsonLineFormatter;
use App\Shared\Infrastructure\Logging\LogRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as OutboundRequest;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\RecordsItsContext;
use Tests\TestCase;

/**
 * Every log line says which request, tenant, principal and route it belongs
 * to, and the request id follows the work across process boundaries: into
 * queued jobs and outbound HTTP calls.
 */
#[Group('database')]
final class StructuredLoggingTest extends TestCase
{
    use RefreshDatabase;

    private const REQUEST_ID = 'client-supplied-id-0001';

    private TestHandler $lines;

    protected function setUp(): void
    {
        parent::setUp();

        // What the "json" channel does, captured instead of written to stderr.
        $this->lines = new TestHandler;
        $this->lines->setFormatter(new JsonLineFormatter);
        $this->lines->pushProcessor($this->app->make(AddRoute::class));

        $logger = Log::getLogger();
        self::assertInstanceOf(Logger::class, $logger);
        $logger->pushHandler($this->lines);

        RecordsItsContext::$seen = null;
        Http::fake(['partner.example/*' => Http::response('ok')]);

        Route::middleware(['api', 'auth:sanctum,api-key', 'tenant'])->post('/api/v1/_probe', static function (): array {
            Log::info('Probing.', ['step' => 1]);
            RecordsItsContext::dispatch();
            Http::get('https://partner.example/ping');
            Log::info('Probed.');

            return ['ok' => true];
        })->name('api.v1.probe');
    }

    #[Test]
    public function a_request_id_is_accepted_echoed_and_on_every_line_with_tenant_user_and_route(): void
    {
        $tenant = Tenant::factory()->create();
        $user = $this->actingAsMember($tenant);

        $this->postJson('/api/v1/_probe', [], ['X-Request-Id' => self::REQUEST_ID])
            ->assertOk()
            ->assertHeader('X-Request-Id', self::REQUEST_ID);

        foreach (['Probing.', 'Probed.', LogRequest::MESSAGE] as $message) {
            $line = $this->line($message);

            self::assertSame(self::REQUEST_ID, $line['request_id'] ?? null, $message);
            self::assertSame($tenant->id, $line['tenant_id'] ?? null, $message);
            self::assertSame($user->id, $line['user_id'] ?? null, $message);
            self::assertSame('api.v1.probe', $line['route'] ?? null, $message);
            self::assertArrayNotHasKey('job', $line, $message);
        }

        self::assertSame(['step' => 1], $this->line('Probing.')['context']);

        $access = $this->line(LogRequest::MESSAGE);
        self::assertSame('info', $access['level']);
        self::assertSame('POST', $access['context']['method']);
        self::assertSame(200, $access['context']['status']);
        self::assertIsNumeric($access['context']['duration_ms']);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z$/', $access['timestamp']);
    }

    #[Test]
    public function a_request_without_an_id_gets_one(): void
    {
        $this->actingAsMember();

        $id = $this->postJson('/api/v1/_probe')->assertOk()->headers->get('X-Request-Id');

        self::assertIsString($id);
        self::assertSame($id, $this->line('Probing.')['request_id']);
    }

    #[Test]
    public function the_request_id_tenant_and_user_reach_a_dispatched_job(): void
    {
        $tenant = Tenant::factory()->create();
        $user = $this->actingAsMember($tenant);

        $this->postJson('/api/v1/_probe', [], ['X-Request-Id' => self::REQUEST_ID])->assertOk();

        self::assertNotNull(RecordsItsContext::$seen);
        self::assertSame(self::REQUEST_ID, RecordsItsContext::$seen['request_id'] ?? null);
        self::assertSame($tenant->id, RecordsItsContext::$seen['tenant_id'] ?? null);
        self::assertSame($user->id, RecordsItsContext::$seen['user_id'] ?? null);
        self::assertSame(RecordsItsContext::class, RecordsItsContext::$seen['job'] ?? null);

        $line = $this->line('Job ran.');
        self::assertSame(self::REQUEST_ID, $line['request_id']);
        self::assertSame(RecordsItsContext::class, $line['job']);
    }

    #[Test]
    public function the_request_id_is_sent_on_outbound_http_calls(): void
    {
        $this->actingAsMember();

        $this->postJson('/api/v1/_probe', [], ['X-Request-Id' => self::REQUEST_ID])->assertOk();

        Http::assertSent(static fn (OutboundRequest $request): bool => $request->url() === 'https://partner.example/ping'
            && $request->header('X-Request-Id') === [self::REQUEST_ID]);
    }

    #[Test]
    public function a_failed_request_is_logged_with_its_status(): void
    {
        $this->getJson('/api/v1/tenant', ['X-Request-Id' => self::REQUEST_ID])->assertUnauthorized();

        $access = $this->line(LogRequest::MESSAGE);
        self::assertSame(401, $access['context']['status']);
        self::assertSame(self::REQUEST_ID, $access['request_id']);
        self::assertSame('api.v1.tenant.show', $access['route']);
        self::assertArrayNotHasKey('tenant_id', $access);
    }

    #[Test]
    public function health_probes_are_not_logged(): void
    {
        $this->get('/up')->assertOk();

        self::assertFalse($this->lines->hasInfoThatContains(LogRequest::MESSAGE));
    }

    /**
     * The one captured line with this message, decoded.
     *
     * @return array<string, mixed>
     */
    private function line(string $message): array
    {
        $matching = array_values(array_filter(
            $this->lines->getRecords(),
            static fn (LogRecord $record): bool => $record->message === $message,
        ));

        self::assertCount(1, $matching, sprintf('Expected one "%s" line.', $message));
        self::assertIsString($matching[0]->formatted);
        self::assertStringEndsWith("\n", $matching[0]->formatted);
        self::assertSame(1, substr_count($matching[0]->formatted, "\n"), 'A line is one line.');

        $line = json_decode($matching[0]->formatted, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($line);

        return $line;
    }

    protected function tearDown(): void
    {
        Context::flush();

        parent::tearDown();
    }
}
