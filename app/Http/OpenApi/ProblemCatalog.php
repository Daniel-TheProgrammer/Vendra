<?php

declare(strict_types=1);

namespace App\Http\OpenApi;

use App\Modules\Identity\Domain\ActionNotPermitted;
use App\Modules\Identity\Domain\MembershipRole;
use App\Modules\Identity\Domain\Permission;
use App\Modules\Identity\Domain\TenantAccessDenied;
use App\Modules\Tenancy\Domain\TenantSuspended;
use App\Shared\Application\Query\InvalidCursor;
use App\Shared\Domain\Exception\DomainException;
use App\Shared\Infrastructure\Http\Idempotency\IdempotencyProblem;
use App\Shared\Infrastructure\Http\Middleware\AssignRequestId;
use App\Shared\Infrastructure\Http\Problem\ProblemDetails;
use App\Shared\Infrastructure\Http\Problem\ProblemRenderer;
use App\Shared\Infrastructure\OpenApi\ProblemResponse;
use App\Shared\Infrastructure\RateLimiting\Bucket;
use App\Shared\Infrastructure\RateLimiting\Decision;
use App\Shared\Infrastructure\RateLimiting\RateLimitExceeded;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Routing\Exceptions\InvalidSignatureException;
use Illuminate\Routing\Route;
use Illuminate\Validation\ValidationException;
use ReflectionAttribute;
use ReflectionClass;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\GoneHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotAcceptableHttpException;
use Throwable;

/**
 * Every problem an endpoint can answer with, rendered by the real
 * ProblemRenderer so the documented examples are exactly what clients get.
 *
 * Most follow from the route: its middleware (authentication, permissions,
 * idempotency, rate limits), its method (body limits), its parameters (404),
 * its query (cursors) and its validation. Business-rule failures are declared
 * on the controller method with #[ProblemResponse].
 */
final readonly class ProblemCatalog
{
    /** Fixed values, so regenerating the document changes nothing. */
    private const EXAMPLE_ID = '01938f4e-7a5c-7d2e-9c1b-3f6a2b8e4d10';

    private const EXAMPLE_REQUEST_ID = '01938f4e-7a5c-7f00-8a11-5b2d9e0c7a42';

    private const BODY_METHODS = ['POST', 'PUT', 'PATCH'];

    public function __construct(
        private ProblemRenderer $renderer,
    ) {}

    /**
     * @param  list<int>  $inferredStatuses  error statuses the generator found in the controller
     * @param  list<string>  $queryParameters
     * @return array<int, list<ProblemDetails>> problems by status, ascending, one per type
     */
    public function forRoute(Route $route, string $method, array $inferredStatuses, array $queryParameters, bool $deprecated): array
    {
        $has = static fn (string $name): bool => RouteMiddleware::has($route, $name);

        $exceptions = [];

        if ($has('auth')) {
            $exceptions[] = new AuthenticationException;
        }

        // RequirePermission: the role (or an API key's scopes) lacks the
        // permission, or the principal is not a member of the tenant.
        if ($has('permission')) {
            $exceptions[] = ActionNotPermitted::missingPermission(MembershipRole::ReadOnly, Permission::MembersManage);
            $exceptions[] = TenantAccessDenied::create();
        }

        if ($has('tenant')) {
            $exceptions[] = TenantSuspended::withSlug('acme');
        }

        if ($has('signed')) {
            $exceptions[] = new InvalidSignatureException;
        }

        if ($route->parameterNames() !== []) {
            $exceptions[] = new ModelNotFoundException;
        }

        $exceptions[] = new NotAcceptableHttpException('This endpoint produces application/json.');

        if (in_array($method, self::BODY_METHODS, true)) {
            $exceptions[] = new HttpException(Response::HTTP_REQUEST_ENTITY_TOO_LARGE, 'The request body is 2097152 bytes; this endpoint accepts at most 1048576.');
        }

        if ($has('idempotent')) {
            $exceptions[] = IdempotencyProblem::missing();
            $exceptions[] = IdempotencyProblem::malformed();
            $exceptions[] = IdempotencyProblem::inFlight(1);
            $exceptions[] = IdempotencyProblem::reusedWithDifferentRequest();
        }

        if (in_array('cursor', $queryParameters, true)) {
            $exceptions[] = new InvalidCursor;
        }

        if (in_array(422, $inferredStatuses, true)) {
            $exceptions[] = ValidationException::withMessages(['name' => ['The name field is required.']]);
        }

        if ($deprecated) {
            $exceptions[] = new GoneHttpException('This endpoint was retired on 2027-05-31.');
        }

        $exceptions[] = new RateLimitExceeded(Decision::from([new Bucket('example', 'tenant', 60, 60)], [0.0], false, 1));

        $request = $this->exampleRequest();
        $problems = [
            ...array_map(fn (Throwable $e): ProblemDetails => $this->renderer->problemFor($e, $request), $exceptions),
            ...$this->declaredFailures($route, $request),
        ];

        // Anything else the generator inferred from the controller body.
        $covered = array_map(static fn (ProblemDetails $problem): int => $problem->status, $problems);

        foreach (array_diff($inferredStatuses, $covered) as $status) {
            $problems[] = $this->renderer->problemFor(new HttpException($status), $request);
        }

        $byStatus = [];

        foreach ($problems as $problem) {
            $byStatus[$problem->status][$problem->type] ??= $this->withoutEmptyDetail($problem);
        }

        ksort($byStatus);

        return array_map(array_values(...), $byStatus);
    }

    /**
     * The stable members of a failure a #[ProblemResponse] names. The
     * exception is built without its constructor: it must describe itself
     * (status, type, title) without the state a real failure carries, which
     * ProblemResponseTest holds every domain exception to. Its detail and
     * extensions depend on that state, so they are left out.
     *
     * @param  class-string<DomainException>  $exception
     */
    public static function describe(string $exception, ?Request $request = null): ProblemDetails
    {
        $failure = (new ReflectionClass($exception))->newInstanceWithoutConstructor();
        $requestId = $request?->attributes->get(AssignRequestId::ATTRIBUTE);

        return new ProblemDetails(
            status: $failure->status(),
            type: $failure->type(),
            title: $failure->title(),
            instance: $request instanceof Request ? '/'.$request->path() : null,
            extensions: is_string($requestId) ? ['request_id' => $requestId] : [],
        );
    }

    /**
     * @return list<ProblemDetails>
     */
    private function declaredFailures(Route $route, Request $request): array
    {
        $attributes = ControllerMethod::of($route)?->getAttributes(ProblemResponse::class) ?? [];

        return array_map(
            static fn (ReflectionAttribute $attribute): ProblemDetails => self::describe($attribute->newInstance()->exception, $request),
            $attributes,
        );
    }

    /**
     * One request for every example, so an example (keyed by its type) is the
     * same wherever it appears and is documented once.
     */
    private function exampleRequest(): Request
    {
        $request = Request::create('/api/v1/orders/'.self::EXAMPLE_ID);
        $request->attributes->set(AssignRequestId::ATTRIBUTE, self::EXAMPLE_REQUEST_ID);

        return $request;
    }

    private function withoutEmptyDetail(ProblemDetails $problem): ProblemDetails
    {
        if ($problem->detail !== '') {
            return $problem;
        }

        return new ProblemDetails($problem->status, $problem->type, $problem->title, null, $problem->instance, $problem->extensions, $problem->headers);
    }
}
