<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Domain;

/**
 * Reports that can be exported as CSV. The file holds the same rows the
 * report endpoint returns, without its row limit.
 */
enum ExportableReport: string
{
    case Sales = 'sales';
    case TopProducts = 'top_products';
    case ProductSales = 'product_sales';
}
