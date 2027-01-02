<?php

declare(strict_types=1);

namespace Tests\Unit\Shared\Infrastructure;

use App\Shared\Infrastructure\Observability\Causation;
use ArrayObject;
use Illuminate\Events\Dispatcher;
use Illuminate\Log\Context\Repository as Context;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\SDK\Trace\ImmutableSpan;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Work that waits in a table is resumed as part of what caused it: the same
 * correlation fields, the same trace.
 */
final class CausationTest extends TestCase
{
    /** @var ArrayObject<int, ImmutableSpan> */
    private ArrayObject $exported;

    private TracerProvider $tracers;

    private Context $context;

    private Causation $causation;

    protected function setUp(): void
    {
        parent::setUp();

        $this->exported = new ArrayObject;
        $this->tracers = new TracerProvider(new SimpleSpanProcessor(new InMemoryExporter($this->exported)));
        $this->context = new Context(new Dispatcher);
        $this->causation = new Causation($this->context, $this->tracers, TraceContextPropagator::getInstance());
    }

    /**
     * What a request would capture: its correlation fields and its trace.
     *
     * @return array{carrier: array<string, string>, trace: string, span: string}
     */
    private function captureInARequest(): array
    {
        $this->context->add(['request_id' => 'req-1', 'user_id' => 'user-1', 'tenant_id' => 'tenant-1', 'job' => 'SomeJob']);
        $request = $this->tracers->getTracer('test')->spanBuilder('POST /orders')->startSpan();
        $scope = $request->activate();

        try {
            $carrier = $this->causation->capture();
        } finally {
            $scope->detach();
            $request->end();
        }

        $this->context->flush();

        return ['carrier' => $carrier, 'trace' => $request->getContext()->getTraceId(), 'span' => $request->getContext()->getSpanId()];
    }

    private function span(string $name): ImmutableSpan
    {
        foreach ($this->exported as $span) {
            if ($span->getName() === $name) {
                return $span;
            }
        }

        self::fail(sprintf('No "%s" span was exported.', $name));
    }

    #[Test]
    public function it_captures_who_caused_the_work_and_the_trace_but_not_the_unit_of_work(): void
    {
        $captured = $this->captureInARequest();

        self::assertSame(['request_id', 'user_id', 'traceparent'], array_keys($captured['carrier']));
        self::assertStringStartsWith(sprintf('00-%s-%s-', $captured['trace'], $captured['span']), $captured['carrier']['traceparent']);
    }

    #[Test]
    public function nothing_is_captured_when_nothing_caused_the_work(): void
    {
        self::assertSame([], $this->causation->capture());
    }

    #[Test]
    public function resumed_work_logs_and_traces_as_part_of_what_caused_it(): void
    {
        $captured = $this->captureInARequest();

        $during = $this->causation->resume($captured['carrier'], 'outbox.publish orders.order_placed', fn (): array => [
            'context' => $this->context->all(),
            'trace' => Span::getCurrent()->getContext()->getTraceId(),
        ]);

        self::assertSame(['request_id' => 'req-1', 'user_id' => 'user-1'], $during['context']);
        self::assertSame($captured['trace'], $during['trace']);

        $span = $this->span('outbox.publish orders.order_placed');
        self::assertSame($captured['trace'], $span->getTraceId());
        self::assertSame($captured['span'], $span->getParentSpanId());
        self::assertSame(SpanKind::KIND_CONSUMER, $span->getKind());

        self::assertSame([], $this->context->all(), 'the fields end with the work');
        self::assertFalse(Span::getCurrent()->getContext()->isValid(), 'the span ends with the work');
    }

    #[Test]
    public function work_without_a_recorded_cause_still_runs(): void
    {
        self::assertSame('done', $this->causation->resume([], 'outbox.publish orders.order_placed', static fn (): string => 'done'));
        self::assertSame([], $this->context->all());
    }

    #[Test]
    public function a_failure_is_recorded_on_the_span_and_rethrown(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('search is down');

        try {
            $this->causation->resume([], 'outbox.publish orders.order_placed', static function (): string {
                throw new RuntimeException('search is down');
            });
        } finally {
            $span = $this->span('outbox.publish orders.order_placed');
            self::assertSame(StatusCode::STATUS_ERROR, $span->getStatus()->getCode());
            self::assertSame('exception', $span->getEvents()[0]->getName());
        }
    }
}
