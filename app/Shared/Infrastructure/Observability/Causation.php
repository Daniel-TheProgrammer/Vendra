<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Observability;

use App\Shared\Infrastructure\Logging\LogContext;
use Illuminate\Log\Context\Repository as Context;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\API\Trace\TracerProviderInterface;
use OpenTelemetry\Context\Propagation\TextMapPropagatorInterface;
use Throwable;

/**
 * Carries "what caused this" across a boundary the framework does not know
 * about. Queued jobs and HTTP calls are handled by Laravel's Context and the
 * OpenTelemetry instrumentation; work that waits in a table (the outbox) is
 * not, so whoever writes the row captures a carrier and whoever picks it up
 * resumes it: the same request id on the log lines, the same trace.
 */
final readonly class Causation
{
    /** Who and what caused the work; the tenant travels with the work itself. */
    private const FIELDS = [LogContext::REQUEST_ID, LogContext::USER_ID, LogContext::API_KEY_ID];

    private const TRACER = 'vendra';

    public function __construct(
        private Context $context,
        private TracerProviderInterface $tracers,
        private TextMapPropagatorInterface $propagator,
    ) {}

    /**
     * The correlation fields and the trace context (W3C traceparent) of the
     * work in progress. Empty outside a request with tracing off.
     *
     * @return array<string, string>
     */
    public function capture(): array
    {
        $carrier = [];

        foreach (self::FIELDS as $field) {
            $value = $this->context->get($field);

            if (is_string($value) && $value !== '') {
                $carrier[$field] = $value;
            }
        }

        $this->propagator->inject($carrier);

        /** @var array<string, string> $carrier */
        return $carrier;
    }

    /**
     * Runs the work as a continuation of what the carrier was captured in:
     * its correlation fields on every log line, and a span in its trace.
     * Both end with the work.
     *
     * @template T
     *
     * @param  array<string, string>  $carrier
     * @param  non-empty-string  $operation  the span's name
     * @param  callable(): T  $work
     * @return T
     */
    public function resume(array $carrier, string $operation, callable $work): mixed
    {
        $span = $this->tracers->getTracer(self::TRACER)
            ->spanBuilder($operation)
            ->setParent($this->propagator->extract($carrier))
            ->setSpanKind(SpanKind::KIND_CONSUMER)
            ->startSpan();
        $scope = $span->activate();

        try {
            return $this->context->scope($work, array_intersect_key($carrier, array_flip(self::FIELDS)));
        } catch (Throwable $failure) {
            $span->recordException($failure);
            $span->setStatus(StatusCode::STATUS_ERROR, $failure->getMessage());

            throw $failure;
        } finally {
            $scope->detach();
            $span->end();
        }
    }
}
