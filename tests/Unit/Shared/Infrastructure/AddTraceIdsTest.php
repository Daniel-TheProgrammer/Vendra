<?php

declare(strict_types=1);

namespace Tests\Unit\Shared\Infrastructure;

use App\Shared\Infrastructure\Logging\AddTraceIds;
use DateTimeImmutable;
use Monolog\Level;
use Monolog\LogRecord;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanContext;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class AddTraceIdsTest extends TestCase
{
    private const TRACE_ID = '4bf92f3577b34da6a3ce929d0e0e4736';

    private const SPAN_ID = '00f067aa0ba902b7';

    private function record(): LogRecord
    {
        return new LogRecord(new DateTimeImmutable, 'testing', Level::Info, 'Something happened.');
    }

    #[Test]
    public function a_line_written_inside_a_span_carries_its_trace_and_span_ids(): void
    {
        $scope = Span::wrap(SpanContext::create(self::TRACE_ID, self::SPAN_ID))->activate();

        try {
            $record = (new AddTraceIds)($this->record());
        } finally {
            $scope->detach();
        }

        self::assertSame(['trace_id' => self::TRACE_ID, 'span_id' => self::SPAN_ID], $record->extra);
    }

    #[Test]
    public function a_line_written_outside_a_span_is_left_alone(): void
    {
        self::assertSame([], (new AddTraceIds)($this->record())->extra);
    }
}
