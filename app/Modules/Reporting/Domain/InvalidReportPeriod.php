<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Domain;

use App\Shared\Domain\Exception\DomainException;

final class InvalidReportPeriod extends DomainException
{
    public function type(): string
    {
        return 'invalid-report-period';
    }

    public function title(): string
    {
        return 'Invalid report period';
    }
}
