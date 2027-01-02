<?php

declare(strict_types=1);

namespace App\Modules\Search\Infrastructure\Meilisearch;

use App\Modules\Search\Application\Engine\Filter;
use App\Modules\Search\Application\Engine\FilterOperator;

/**
 * Renders filters as a Meilisearch filter expression. Attribute names were
 * checked when the filter was made; every value is rendered as a quoted
 * string or an integer, so a value can never close its quotes and add a
 * condition of its own.
 */
final class FilterExpression
{
    /**
     * @param  list<Filter>  $filters
     */
    public static function of(array $filters): string
    {
        return implode(' AND ', array_map(self::condition(...), $filters));
    }

    public static function literal(string|int $value): string
    {
        if (is_int($value)) {
            return (string) $value;
        }

        return '"'.addcslashes($value, '"\\').'"';
    }

    private static function condition(Filter $filter): string
    {
        $value = $filter->value;

        if ($filter->operator === FilterOperator::In && is_array($value)) {
            return sprintf('%s IN [%s]', $filter->field, implode(', ', array_map(self::literal(...), $value)));
        }

        return sprintf('%s %s %s', $filter->field, $filter->operator->value, self::literal(is_array($value) ? '' : $value));
    }
}
