<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Domain;

/**
 * How sales are grouped. Weeks start on Monday (ISO 8601); all periods are
 * UTC calendar periods.
 */
enum Granularity: string
{
    case Day = 'day';
    case Week = 'week';
    case Month = 'month';
}
