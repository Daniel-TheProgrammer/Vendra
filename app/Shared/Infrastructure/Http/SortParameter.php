<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Http;

use App\Shared\Application\Query\Sort;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Reads `sort` from the query string (docs/api-conventions.md): comma-separated
 * fields, "-" for descending. Unknown fields are a 422 on `sort`.
 */
final class SortParameter
{
    /**
     * @param  list<string>  $allowed
     *
     * @throws ValidationException
     */
    public static function fromRequest(Request $request, array $allowed, string $default = '-created_at'): Sort
    {
        $value = $request->query('sort');

        if ($value === null || $value === '') {
            return Sort::parse($default, $allowed);
        }

        if (! is_string($value) || strlen($value) > 100) {
            throw ValidationException::withMessages(['sort' => 'The sort must be a comma-separated list of fields.']);
        }

        try {
            return Sort::parse($value, $allowed);
        } catch (InvalidArgumentException $invalid) {
            throw ValidationException::withMessages(['sort' => $invalid->getMessage()]);
        }
    }
}
