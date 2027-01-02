<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Logging;

use DateTimeZone;
use Monolog\Formatter\NormalizerFormatter;
use Monolog\LogRecord;
use Throwable;

/**
 * One JSON object per line, shaped for a log store rather than for reading:
 *
 *   {"timestamp":"2026-11-30T09:15:02.123456Z","level":"info","message":"…",
 *    "request_id":"…","tenant_id":"…","user_id":"…","route":"api.v1.orders.store",
 *    "context":{…}}
 *
 * The correlation fields come from Laravel's Context (LogContext), which the
 * framework copies into every record's "extra" and carries into queued jobs.
 * A caller may also pass one with the message. They sit at the top level so
 * every line can be filtered by them; whatever else the caller passed stays
 * under "context".
 */
final class JsonLineFormatter extends NormalizerFormatter
{
    public function __construct()
    {
        parent::__construct('Y-m-d\TH:i:s.u\Z');
    }

    public function format(LogRecord $record): string
    {
        $context = $record->context;
        $exception = $context['exception'] ?? null;
        unset($context['exception']);

        $line = [
            'timestamp' => $record->datetime->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z'),
            'level' => strtolower($record->level->name),
            'message' => $record->message,
            'channel' => $record->channel,
        ];

        foreach (LogContext::FIELDS as $field) {
            $value = $context[$field] ?? $record->extra[$field] ?? null;
            unset($context[$field]);

            if (is_scalar($value) && $value !== '') {
                $line[$field] = $value;
            }
        }

        if ($context !== []) {
            $line['context'] = $this->normalize($context);
        }

        if ($exception instanceof Throwable) {
            $line['exception'] = [
                'class' => $exception::class,
                'message' => $exception->getMessage(),
                'file' => $exception->getFile().':'.$exception->getLine(),
                'trace' => array_slice(explode("\n", $exception->getTraceAsString()), 0, 30),
            ];
        }

        return $this->toJson($line, true)."\n";
    }
}
