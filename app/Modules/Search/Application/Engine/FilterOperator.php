<?php

declare(strict_types=1);

namespace App\Modules\Search\Application\Engine;

enum FilterOperator: string
{
    case Equals = '=';
    case In = 'IN';
    case LessThan = '<';
    case AtLeast = '>=';
    case AtMost = '<=';
}
