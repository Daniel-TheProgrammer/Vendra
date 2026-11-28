<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Domain;

use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;

/**
 * A range of whole UTC days, both ends included.
 */
final readonly class ReportPeriod
{
    public const MAX_DAYS = 1096;

    private function __construct(public CarbonImmutable $from, public CarbonImmutable $to) {}

    /**
     * @param  string  $from  Y-m-d
     * @param  string  $to  Y-m-d, included
     *
     * @throws InvalidReportPeriod
     */
    public static function between(string $from, string $to): self
    {
        try {
            $first = CarbonImmutable::createFromFormat('!Y-m-d', $from, 'UTC');
            $last = CarbonImmutable::createFromFormat('!Y-m-d', $to, 'UTC');
        } catch (InvalidFormatException) {
            $first = $last = null;
        }

        if (! $first instanceof CarbonImmutable || ! $last instanceof CarbonImmutable || $first->toDateString() !== $from || $last->toDateString() !== $to) {
            throw new InvalidReportPeriod('Dates are calendar days: YYYY-MM-DD.');
        }

        if ($last->lessThan($first)) {
            throw new InvalidReportPeriod('"to" is before "from".');
        }

        if ($first->diffInDays($last) >= self::MAX_DAYS) {
            throw new InvalidReportPeriod(sprintf('A report covers at most %d days.', self::MAX_DAYS));
        }

        return new self($first, $last);
    }

    /**
     * The instant just after the last day: the exclusive end.
     */
    public function until(): CarbonImmutable
    {
        return $this->to->addDay();
    }

    /**
     * @return array{from: string, to: string}
     */
    public function toArray(): array
    {
        return ['from' => $this->from->toDateString(), 'to' => $this->to->toDateString()];
    }
}
