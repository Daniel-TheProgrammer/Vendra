<?php

declare(strict_types=1);

namespace App\Shared\Application\Query;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\CursorPaginator;
use LogicException;
use UnexpectedValueException;

/**
 * Keyset pagination for every list, with one envelope (data, links, meta
 * with next_cursor and prev_cursor) and one rule for bad cursors.
 */
final class CursorPage
{
    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query  already ordered (Sort::applyTo)
     * @return CursorPaginator<int, TModel>
     *
     * @throws InvalidCursor when the cursor was issued for another sort
     */
    public static function of(Builder $query, int $perPage, int $maxPerPage, ?string $cursor): CursorPaginator
    {
        try {
            $page = $query->cursorPaginate(min(max($perPage, 1), $maxPerPage), ['*'], 'cursor', $cursor);
        } catch (UnexpectedValueException) {
            throw new InvalidCursor('The cursor belongs to a different sort order. Start again without a cursor.');
        }

        if (! $page instanceof CursorPaginator) {
            throw new LogicException(sprintf('Expected a %s, got a %s.', CursorPaginator::class, $page::class));
        }

        return $page;
    }
}
