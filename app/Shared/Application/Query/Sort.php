<?php

declare(strict_types=1);

namespace App\Shared\Application\Query;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * A list's order, as clients ask for it: `sort=-placed_at,number` is
 * placed_at descending, then number ascending.
 *
 * Fields are API names; each list maps them to columns. The order always ends
 * in the primary key, so it is total and cursors are stable. Primary keys are
 * UUIDv7, so "created_at" is the key itself and needs no index of its own.
 */
final readonly class Sort
{
    public const MAX_FIELDS = 3;

    /**
     * @param  non-empty-list<array{field: string, descending: bool}>  $fields
     */
    private function __construct(public array $fields) {}

    /**
     * @param  list<string>  $allowed
     *
     * @throws InvalidArgumentException with a message fit for the client
     */
    public static function parse(string $value, array $allowed): self
    {
        $fields = [];

        foreach (explode(',', $value) as $part) {
            $part = trim($part);
            $descending = str_starts_with($part, '-');
            $field = $descending ? substr($part, 1) : $part;

            if (! in_array($field, $allowed, true)) {
                throw new InvalidArgumentException(sprintf('Cannot sort by "%s". Sortable fields: %s.', $field, implode(', ', $allowed)));
            }

            if (array_key_exists($field, $fields)) {
                throw new InvalidArgumentException(sprintf('"%s" is listed twice.', $field));
            }

            $fields[$field] = ['field' => $field, 'descending' => $descending];
        }

        if (count($fields) > self::MAX_FIELDS) {
            throw new InvalidArgumentException(sprintf('Sort by at most %d fields.', self::MAX_FIELDS));
        }

        return new self(array_values($fields));
    }

    public function toString(): string
    {
        return implode(',', array_map(static fn (array $f): string => ($f['descending'] ? '-' : '').$f['field'], $this->fields));
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  array<string, string>  $columns  API field => column; "created_at" defaults to the key
     * @return Builder<TModel>
     */
    public function applyTo(Builder $query, array $columns = [], string $key = 'id'): Builder
    {
        $columns += ['created_at' => $key];
        $last = false;

        foreach ($this->fields as $field) {
            $column = $columns[$field['field']] ?? $field['field'];
            $query->orderBy($column, $field['descending'] ? 'desc' : 'asc');
            $last = $field['descending'];

            if ($column === $key) {
                return $query;
            }
        }

        $query->orderBy($key, $last ? 'desc' : 'asc');

        return $query;
    }
}
