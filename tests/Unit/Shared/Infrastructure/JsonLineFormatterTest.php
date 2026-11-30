<?php

declare(strict_types=1);

namespace Tests\Unit\Shared\Infrastructure;

use App\Shared\Infrastructure\Logging\JsonLineFormatter;
use DateTimeImmutable;
use DateTimeZone;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class JsonLineFormatterTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function format(array $context = [], array $extra = [], string $message = 'Order placed.'): array
    {
        $formatted = (new JsonLineFormatter)->format(new LogRecord(
            datetime: new DateTimeImmutable('2026-11-30 10:15:02.123456', new DateTimeZone('Europe/Paris')),
            channel: 'production',
            level: Level::Warning,
            message: $message,
            context: $context,
            extra: $extra,
        ));

        self::assertStringEndsWith("\n", $formatted);
        self::assertSame(1, substr_count($formatted, "\n"));

        $line = json_decode($formatted, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($line);

        return $line;
    }

    #[Test]
    public function a_line_has_a_utc_timestamp_level_message_and_channel(): void
    {
        self::assertSame([
            'timestamp' => '2026-11-30T09:15:02.123456Z',
            'level' => 'warning',
            'message' => 'Order placed.',
            'channel' => 'production',
        ], $this->format());
    }

    #[Test]
    public function correlation_fields_are_lifted_to_the_top_level_in_a_fixed_order(): void
    {
        $line = $this->format(
            context: ['order_id' => 'o-1', 'tenant_id' => 't-explicit'],
            extra: ['route' => 'api.v1.orders.store', 'user_id' => 'u-1', 'tenant_id' => 't-context', 'request_id' => 'r-1', 'unrelated' => 'x'],
        );

        self::assertSame(
            ['timestamp', 'level', 'message', 'channel', 'request_id', 'tenant_id', 'user_id', 'route', 'context'],
            array_keys($line),
        );
        // What the caller passed wins over the ambient context.
        self::assertSame('t-explicit', $line['tenant_id']);
        self::assertSame(['order_id' => 'o-1'], $line['context']);
    }

    #[Test]
    public function empty_and_non_scalar_correlation_values_are_left_out(): void
    {
        $line = $this->format(extra: ['request_id' => '', 'tenant_id' => null, 'user_id' => ['x']]);

        self::assertArrayNotHasKey('request_id', $line);
        self::assertArrayNotHasKey('tenant_id', $line);
        self::assertArrayNotHasKey('user_id', $line);
    }

    #[Test]
    public function an_exception_is_described_on_the_same_line(): void
    {
        $line = $this->format(context: ['exception' => new RuntimeException("Gateway said:\nno")]);

        self::assertSame(RuntimeException::class, $line['exception']['class']);
        self::assertSame("Gateway said:\nno", $line['exception']['message']);
        self::assertStringContainsString('JsonLineFormatterTest.php:', $line['exception']['file']);
        self::assertIsArray($line['exception']['trace']);
        self::assertLessThanOrEqual(30, count($line['exception']['trace']));
        self::assertArrayNotHasKey('context', $line);
    }

    #[Test]
    public function values_that_are_not_json_are_normalised(): void
    {
        $line = $this->format(context: ['at' => new DateTimeImmutable('2026-11-30T09:00:00Z'), 'binary' => "\xB1\x31"]);

        self::assertSame('2026-11-30T09:00:00.000000Z', $line['context']['at']);
        self::assertIsString($line['context']['binary']);
    }
}
