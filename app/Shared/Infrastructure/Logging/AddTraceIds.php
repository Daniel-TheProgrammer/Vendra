<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Logging;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use OpenTelemetry\API\Trace\Span;

/**
 * Stamps each log line with the trace and span it was written in, so a line
 * in Loki opens its trace in Tempo and a span lists its lines. Without an
 * active, sampled-or-not valid span (tracing off, a console command) the
 * line is left alone.
 */
final class AddTraceIds implements ProcessorInterface
{
    public function __invoke(LogRecord $record): LogRecord
    {
        $span = Span::getCurrent()->getContext();

        if ($span->isValid()) {
            $record->extra[LogContext::TRACE_ID] = $span->getTraceId();
            $record->extra[LogContext::SPAN_ID] = $span->getSpanId();
        }

        return $record;
    }
}
