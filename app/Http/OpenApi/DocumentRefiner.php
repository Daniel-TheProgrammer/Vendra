<?php

declare(strict_types=1);

namespace App\Http\OpenApi;

use App\Shared\Infrastructure\Http\Problem\ProblemDetails;
use App\Shared\Infrastructure\OpenApi\CreatesOnFirstWrite;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use LogicException;
use stdClass;
use Symfony\Component\HttpFoundation\Response;

/**
 * Turns the document the generator infers from the code into the one we
 * publish: every error as Problem Details with real examples, security,
 * rate limit, caching and deprecation headers, operations grouped by module,
 * and nothing environment specific, so the same code always produces the
 * same bytes.
 */
final readonly class DocumentRefiner
{
    private const SECURITY_SCHEME = 'bearerAuth';

    public function __construct(
        private Router $router,
        private ProblemCatalog $problems,
        private QueryConventions $conventions,
        private OperationSummary $summaries,
        private Config $config,
    ) {}

    /**
     * @param  array<string, mixed>  $document
     * @return array<string, mixed>
     */
    public function refine(array $document): array
    {
        $routes = $this->routesByName();
        $paths = [];
        $examples = [];
        $tags = [];

        foreach (Node::map($document, 'paths') as $path => $operations) {
            foreach (Node::map($operations) as $method => $operation) {
                $operation = Node::map($operation);
                $name = 'api.'.Node::string($operation, 'operationId');
                $route = $routes[$name] ?? throw new LogicException(sprintf(
                    'No route named "%s" for %s %s: operation ids must be route names.',
                    $name,
                    strtoupper((string) $method),
                    $path,
                ));

                if ($this->isExcluded($name)) {
                    continue;
                }

                $operation = $this->refineOperation($operation, $route, strtoupper((string) $method), $name, $examples);
                $paths[$path][$method] = $operation;
                $tags[] = Node::map($operation, 'tags')[0] ?? null;
            }
        }

        $tags = array_values(array_unique(array_filter($tags, is_string(...))));
        sort($tags);
        ksort($examples);

        $components = Node::map($document, 'components');
        // The generator's own error responses are replaced by Problem Details.
        unset($components['responses']);
        $components['schemas'] = [...Node::map($components, 'schemas'), 'Problem' => ProblemSchema::definition()];
        $components['examples'] = $examples;
        $components['headers'] = Headers::definitions();
        $components['securitySchemes'] = [
            self::SECURITY_SCHEME => [
                'type' => 'http',
                'scheme' => 'bearer',
                'description' => 'A personal access token (POST /auth/login or /auth/tokens) or an API key (POST /api-keys), sent as `Authorization: Bearer <token>`.',
            ],
        ];
        ksort($components);

        return array_map(self::integral(...), [
            'openapi' => $document['openapi'] ?? '3.1.0',
            'info' => [
                'title' => 'Vendra API',
                'version' => $this->config->string('api.openapi.version'),
                'description' => $this->config->string('api.openapi.description'),
            ],
            'servers' => [
                ['url' => '/api', 'description' => 'Every version is served under /api/<version> (ADR 0013).'],
            ],
            'tags' => array_map(static fn (string $tag): array => ['name' => $tag], $tags),
            'paths' => $paths,
            'components' => $components,
        ]);
    }

    /**
     * Validation rules evaluate to floats (max:100 becomes 100.0); a limit in
     * the document is an integer.
     */
    private static function integral(mixed $node): mixed
    {
        if (is_float($node) && floor($node) === $node && abs($node) < PHP_INT_MAX) {
            return (int) $node;
        }

        if (is_array($node)) {
            return array_map(self::integral(...), $node);
        }

        if ($node instanceof stdClass) {
            return (object) array_map(self::integral(...), get_object_vars($node));
        }

        return $node;
    }

    /**
     * @param  array<array-key, mixed>  $operation
     * @param  array<string, array<string, mixed>>  $examples  problem examples by type, shared by all operations
     * @return array<array-key, mixed>
     */
    private function refineOperation(array $operation, Route $route, string $method, string $name, array &$examples): array
    {
        $responses = Node::map($operation, 'responses');
        $inferredErrors = array_values(array_filter(array_map(intval(...), array_keys($responses)), static fn (int $status): bool => $status >= 400));
        $responses = array_filter($responses, static fn (int|string $status): bool => (int) $status < 400, ARRAY_FILTER_USE_KEY);

        $parameters = array_values(Node::map($operation, 'parameters'));
        $queryParameters = [];

        foreach ($parameters as $parameter) {
            $parameter = Node::map($parameter);

            if (($parameter['in'] ?? null) === 'query') {
                $queryParameters[] = Node::string($parameter, 'name');
            }
        }

        foreach ($this->conventions->parametersFor($route) as $parameter) {
            if (! in_array($parameter['name'], $queryParameters, true)) {
                $parameters[] = $parameter;
                $queryParameters[] = (string) $parameter['name'];
            }
        }

        if ($parameters !== []) {
            $operation['parameters'] = $parameters;
        }

        $deprecated = array_key_exists($name, $this->config->array('api.deprecations', []));
        $limited = RouteMiddleware::has($route, 'tenant');

        foreach ($responses as $status => $response) {
            $responses[$status] = $this->successHeaders($this->bareMediaTypes(Node::map($response)), $method, $limited, $deprecated);
        }

        $createsOnFirstWrite = ControllerMethod::of($route)?->getAttributes(CreatesOnFirstWrite::class) ?? [];

        if ($createsOnFirstWrite !== [] && isset($responses['200']) && ! isset($responses['201'])) {
            $responses['201'] = [...Node::map($responses['200']), 'description' => 'Created: the resource did not exist before this request.'];
        }

        if ($method === 'GET' && isset($responses['200']) && $this->isJson(Node::map($responses['200']))) {
            $responses['304'] = ['description' => 'Not modified: the representation still matches the ETag sent in If-None-Match.'];
        }

        foreach ($this->problems->forRoute($route, $method, $inferredErrors, $queryParameters, $deprecated) as $status => $problems) {
            $responses[(string) $status] = $this->problemResponse($status, $problems, $examples);
        }

        ksort($responses);

        // Controller doc comments are notes for developers; they read better
        // as a description under a summary named after the operation.
        $notes = array_filter([$operation['summary'] ?? null, $operation['description'] ?? null], is_string(...));
        unset($operation['summary'], $operation['description']);

        return [
            'operationId' => $operation['operationId'],
            'summary' => $this->summaries->for($name),
            ...($notes !== [] ? ['description' => implode("\n\n", $notes)] : []),
            'tags' => [$this->tagOf($route, $name)],
            ...($deprecated ? ['deprecated' => true] : []),
            ...array_diff_key($operation, ['operationId' => true, 'tags' => true, 'responses' => true]),
            'responses' => $responses,
            'security' => RouteMiddleware::has($route, 'auth') ? [[self::SECURITY_SCHEME => []]] : [],
        ];
    }

    /**
     * @param  array<array-key, mixed>  $response
     * @return array<array-key, mixed>
     */
    private function successHeaders(array $response, string $method, bool $limited, bool $deprecated): array
    {
        $headers = Node::map($response, 'headers');

        if ($limited) {
            foreach (['RateLimit-Limit', 'RateLimit-Remaining', 'RateLimit-Reset'] as $header) {
                $headers[$header] = Headers::ref($header);
            }
        }

        if ($method === 'GET' && $this->isJson($response)) {
            $headers['ETag'] = Headers::ref('ETag');
        }

        if ($deprecated) {
            foreach (['Deprecation', 'Sunset', 'Link'] as $header) {
                $headers[$header] = Headers::ref($header);
            }
        }

        if ($headers !== []) {
            ksort($headers);
            $response['headers'] = $headers;
        }

        return $response;
    }

    /**
     * Content is keyed by media type alone ("text/csv", not
     * "text/csv; charset=UTF-8"), which is what clients and validators match.
     *
     * @param  array<array-key, mixed>  $response
     * @return array<array-key, mixed>
     */
    private function bareMediaTypes(array $response): array
    {
        if (! isset($response['content'])) {
            return $response;
        }

        $content = [];

        foreach (Node::map($response, 'content') as $mediaType => $media) {
            $content[trim(explode(';', (string) $mediaType)[0])] = $media;
        }

        $response['content'] = $content;

        return $response;
    }

    /**
     * @param  list<ProblemDetails>  $problems
     * @param  array<string, array<string, mixed>>  $examples
     * @return array<string, mixed>
     */
    private function problemResponse(int $status, array $problems, array &$examples): array
    {
        $references = [];

        foreach ($problems as $problem) {
            $examples[$problem->type] ??= ['summary' => $problem->title, 'value' => $problem->toArray()];
            $references[$problem->type] = ['$ref' => '#/components/examples/'.$problem->type];
        }

        ksort($references);

        $response = [
            'description' => Response::$statusTexts[$status] ?? 'Error',
            'content' => [
                ProblemDetails::CONTENT_TYPE => [
                    'schema' => ['$ref' => '#/components/schemas/Problem'],
                    'examples' => $references,
                ],
            ],
        ];

        if ($status === 409 || $status === 429) {
            $response['headers'] = ['Retry-After' => Headers::ref('Retry-After')];
        }

        return $response;
    }

    /**
     * @param  array<array-key, mixed>  $response
     */
    private function isJson(array $response): bool
    {
        return isset(Node::map($response, 'content')['application/json']);
    }

    private function isExcluded(string $name): bool
    {
        $unversioned = (string) preg_replace('/^api\.v\d+\./', '', $name);

        return in_array($unversioned, $this->config->array('api.openapi.exclude', []), true);
    }

    /**
     * Operations are grouped by version, then by the module serving them
     * ("v1 · Catalog"), so each version reads as a complete API.
     */
    private function tagOf(Route $route, string $name): string
    {
        $version = preg_match('/^api\.(v\d+)\./', $name, $match) === 1 ? $match[1] : 'v1';
        $controller = (string) $route->getControllerClass();
        $module = preg_match('/^App\\\\Modules\\\\(\w+)\\\\/', $controller, $match) === 1 ? $match[1] : 'General';

        return $version.' · '.$module;
    }

    /**
     * @return array<string, Route>
     */
    private function routesByName(): array
    {
        $routes = [];

        foreach ($this->router->getRoutes()->getRoutes() as $route) {
            $name = $route->getName();

            if (is_string($name)) {
                $routes[$name] = $route;
            }
        }

        return $routes;
    }
}
