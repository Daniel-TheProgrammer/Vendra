<?php

declare(strict_types=1);

namespace App\Http\OpenApi;

use App\Shared\Infrastructure\Http\Resources\SparseFieldset;
use App\Shared\Infrastructure\Http\SortParameter;
use Illuminate\Routing\Route;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use ReflectionMethod;

/**
 * The query parameters controllers read through the shared helpers rather
 * than validate() (docs/api-conventions.md), which a generator cannot see:
 *
 *   SortParameter::fromRequest($request, ListOrders::SORTABLE)   ?sort=-placed_at,number
 *   SparseFieldset::fromRequest($request, OrderResource::FIELDS) ?fields=status,total
 *
 * Found in the controller method's syntax tree, with the allowed values read
 * from the constant it passes.
 */
final class QueryConventions
{
    /**
     * @return list<array<string, mixed>> OpenAPI parameter objects
     */
    public function parametersFor(Route $route): array
    {
        $method = $this->controllerMethod($route);

        if (! $method instanceof ClassMethod) {
            return [];
        }

        $parameters = [];

        foreach ((new NodeFinder)->findInstanceOf($method, StaticCall::class) as $call) {
            if (! $call->class instanceof Name || ! $call->name instanceof Identifier || $call->name->toString() !== 'fromRequest') {
                continue;
            }

            $values = $this->constantArgument($call);

            $parameter = match ($call->class->toString()) {
                SortParameter::class => $this->sort($values),
                SparseFieldset::class => $this->fields($values),
                default => null,
            };

            if ($parameter !== null) {
                $parameters[] = $parameter;
            }
        }

        return $parameters;
    }

    /**
     * @param  list<string>  $fields
     * @return array<string, mixed>
     */
    private function sort(array $fields): array
    {
        return [
            'name' => 'sort',
            'in' => 'query',
            'description' => sprintf(
                'Up to three comma-separated fields, each optionally prefixed with "-" for descending order. Sortable: %s. Default: -created_at.',
                implode(', ', $fields),
            ),
            'schema' => ['type' => 'string', 'maxLength' => 100, 'examples' => ['-'.($fields[0] ?? 'created_at')]],
        ];
    }

    /**
     * @param  list<string>  $fields
     * @return array<string, mixed>
     */
    private function fields(array $fields): array
    {
        return [
            'name' => SparseFieldset::PARAMETER,
            'in' => 'query',
            'description' => sprintf('Comma-separated fields to return; id is always included. Available: %s.', implode(', ', $fields)),
            'schema' => ['type' => 'string', 'maxLength' => 500],
        ];
    }

    /**
     * @return list<string>
     */
    private function constantArgument(StaticCall $call): array
    {
        $argument = $call->getArgs()[1]->value ?? null;

        if (! $argument instanceof ClassConstFetch || ! $argument->class instanceof Name || ! $argument->name instanceof Identifier) {
            return [];
        }

        $value = constant($argument->class->toString().'::'.$argument->name->toString());

        return is_array($value) ? array_values(array_filter($value, is_string(...))) : [];
    }

    private function controllerMethod(Route $route): ?ClassMethod
    {
        $reflection = ControllerMethod::of($route);
        $file = $reflection?->getFileName();

        if (! $reflection instanceof ReflectionMethod || $file === false || $file === null) {
            return null;
        }

        $ast = (new ParserFactory)->createForHostVersion()->parse((string) file_get_contents($file)) ?? [];
        $traverser = new NodeTraverser(new NameResolver);
        $ast = $traverser->traverse($ast);

        foreach ((new NodeFinder)->findInstanceOf($ast, ClassMethod::class) as $method) {
            if ($method->name->toString() === $reflection->getName()) {
                return $method;
            }
        }

        return null;
    }
}
