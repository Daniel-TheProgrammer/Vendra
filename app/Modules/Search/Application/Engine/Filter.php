<?php

declare(strict_types=1);

namespace App\Modules\Search\Application\Engine;

use InvalidArgumentException;

/**
 * One condition on a document attribute. Filters are values, never strings
 * a caller wrote: each engine renders them itself, quoting every value, so
 * no input can change the shape of the expression.
 */
final readonly class Filter
{
    /**
     * @param  string|int|list<string>  $value
     */
    private function __construct(
        public string $field,
        public FilterOperator $operator,
        public string|int|array $value,
    ) {
        if (preg_match('/^[a-z][a-z0-9_]*$/', $field) !== 1) {
            throw new InvalidArgumentException(sprintf('"%s" is not a filterable attribute name.', $field));
        }
    }

    public static function equals(string $field, string|int $value): self
    {
        return new self($field, FilterOperator::Equals, $value);
    }

    /**
     * @param  list<string>  $values
     */
    public static function in(string $field, array $values): self
    {
        if ($values === []) {
            throw new InvalidArgumentException('An IN filter needs at least one value.');
        }

        return new self($field, FilterOperator::In, array_values($values));
    }

    public static function lessThan(string $field, int $value): self
    {
        return new self($field, FilterOperator::LessThan, $value);
    }

    public static function atLeast(string $field, int $value): self
    {
        return new self($field, FilterOperator::AtLeast, $value);
    }

    public static function atMost(string $field, int $value): self
    {
        return new self($field, FilterOperator::AtMost, $value);
    }

    /**
     * Whether a document's value for the field satisfies the condition. An
     * array attribute matches when any of its elements does, as in
     * Meilisearch.
     */
    public function matches(mixed $documentValue): bool
    {
        if (is_array($documentValue)) {
            foreach ($documentValue as $element) {
                if ($this->matches($element)) {
                    return true;
                }
            }

            return false;
        }

        return match ($this->operator) {
            FilterOperator::Equals => $documentValue === $this->value,
            FilterOperator::In => is_array($this->value) && in_array($documentValue, $this->value, true),
            FilterOperator::LessThan => is_int($documentValue) && $documentValue < $this->value,
            FilterOperator::AtLeast => is_int($documentValue) && $documentValue >= $this->value,
            FilterOperator::AtMost => is_int($documentValue) && $documentValue <= $this->value,
        };
    }
}
