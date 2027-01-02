<?php

declare(strict_types=1);

namespace App\Http\OpenApi;

use LogicException;

/**
 * Typed access to the nodes of a decoded OpenAPI document, where a map may
 * be an array or (when it must serialise as {}) an object.
 */
final class Node
{
    /**
     * @return array<array-key, mixed>
     */
    public static function map(mixed $node, ?string $key = null): array
    {
        if ($key !== null) {
            $node = is_array($node) ? ($node[$key] ?? []) : [];
        }

        return is_array($node) ? $node : (array) $node;
    }

    /**
     * @param  array<array-key, mixed>  $node
     */
    public static function string(array $node, string $key): string
    {
        $value = $node[$key] ?? null;

        return is_string($value) ? $value : throw new LogicException(sprintf('Expected "%s" to be a string.', $key));
    }
}
