<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Domain;

enum ExportStatus: string
{
    case Pending = 'pending';
    case Ready = 'ready';
    case Failed = 'failed';
    // The file was deleted after its retention; the record stays.
    case Expired = 'expired';
}
