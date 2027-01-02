<?php

declare(strict_types=1);

namespace App\Http\OpenApi;

use Dedoc\Scramble\Contracts\DocumentTransformer;
use Dedoc\Scramble\OpenApiContext;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\Types\MixedType;
use Dedoc\Scramble\Support\Generator\Types\UnknownType;
use SplObjectStorage;

/**
 * Scramble serialises a value it could not infer as a string, which the
 * contract tests then reject when it is a number or an object. Before the
 * document is serialised the two are still distinguishable; an unknown
 * becomes a schema without constraints, which says what is actually known.
 */
final class UnknownTypesAsAnyValue implements DocumentTransformer
{
    /** @var SplObjectStorage<object, null> */
    private SplObjectStorage $seen;

    public function handle(OpenApi $document, OpenApiContext $context): void
    {
        $this->seen = new SplObjectStorage;
        $this->visit($document);
    }

    private function visit(object $node): void
    {
        if ($this->seen->contains($node)) {
            return;
        }

        $this->seen->attach($node);

        foreach (get_object_vars($node) as $property => $value) {
            if (is_object($value) || is_array($value)) {
                $node->{$property} = $this->replace($value);
            }
        }
    }

    /**
     * @param  object|array<array-key, mixed>  $value
     * @return object|array<array-key, mixed>
     */
    private function replace(object|array $value): object|array
    {
        if ($value instanceof UnknownType) {
            $any = new MixedType;
            $any->setDescription($value->description);

            return $any;
        }

        if (is_object($value)) {
            $this->visit($value);

            return $value;
        }

        foreach ($value as $key => $item) {
            if (is_object($item) || is_array($item)) {
                $value[$key] = $this->replace($item);
            }
        }

        return $value;
    }
}
