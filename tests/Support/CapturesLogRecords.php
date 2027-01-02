<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\Log;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Monolog\LogRecord;

/**
 * Keeps what the application logs, so a test can assert on the lines the
 * dashboards and alert rules are built from (docs/observability.md).
 */
trait CapturesLogRecords
{
    private TestHandler $logged;

    private function captureLogRecords(): void
    {
        $logger = Log::getLogger();
        self::assertInstanceOf(Logger::class, $logger);

        $this->logged = new TestHandler;
        $logger->pushHandler($this->logged);
    }

    /**
     * The context of every captured record with this message, oldest first.
     *
     * @return list<array<array-key, mixed>>
     */
    private function logged(string $message): array
    {
        return array_values(array_map(
            static fn (LogRecord $record): array => $record->context,
            array_filter($this->logged->getRecords(), static fn (LogRecord $record): bool => $record->message === $message),
        ));
    }
}
