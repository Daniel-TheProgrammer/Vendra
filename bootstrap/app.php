<?php

declare(strict_types=1);

use App\Http\Middleware\EnforceRateLimits;
use App\Http\Middleware\ResolveTenant;
use App\Http\Middleware\TrustProxies;
use App\Shared\Domain\Exception\DomainException;
use App\Shared\Infrastructure\Http\Idempotency\EnforceIdempotency;
use App\Shared\Infrastructure\Http\Middleware\AssignRequestId;
use App\Shared\Infrastructure\Http\Middleware\ConditionalGet;
use App\Shared\Infrastructure\Http\Middleware\ForceJsonResponse;
use App\Shared\Infrastructure\Http\Middleware\LimitRequestSize;
use App\Shared\Infrastructure\Http\Middleware\NegotiateContent;
use App\Shared\Infrastructure\Http\Middleware\SecurityHeaders;
use App\Shared\Infrastructure\Http\Middleware\ThrottleAnonymousClients;
use App\Shared\Infrastructure\Http\Problem\ProblemRenderer;
use App\Shared\Infrastructure\Http\Versioning\AnnounceDeprecation;
use App\Shared\Infrastructure\Http\Versioning\RequireEnabledVersion;
use App\Shared\Infrastructure\Logging\LogRequest;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\TrustProxies as BaseTrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        apiPrefix: 'api/v1',
        then: static function (): void {
            Route::group([], __DIR__.'/../routes/docs.php');
            Route::group([], __DIR__.'/../routes/health.php');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Global, not in the "api" group: a request that matches no route must
        // still get a correlation id and a JSON problem response.
        $middleware->prepend([
            AssignRequestId::class,
            LogRequest::class,
            SecurityHeaders::class,
            ForceJsonResponse::class,
        ]);

        $middleware->replace(BaseTrustProxies::class, TrustProxies::class);

        // Cheap refusals first: abusive clients, oversized bodies, unacceptable
        // Accept headers. Routes that differ replace LimitRequestSize or
        // NegotiateContent with a parameterised copy (docs/api-conventions.md).
        $middleware->api(
            append: [AnnounceDeprecation::class, ConditionalGet::class],
            prepend: [ThrottleAnonymousClients::class, LimitRequestSize::class, NegotiateContent::class],
        );

        // "tenant" after authentication: who the tenant is, whether it has this
        // API version, then its plan limits.
        $middleware->group('tenant', [
            ResolveTenant::class,
            RequireEnabledVersion::class,
            EnforceRateLimits::class,
        ]);

        $middleware->alias([
            // Last in a route's stack: after authentication, tenant and permission.
            'idempotent' => EnforceIdempotency::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $isApi = static fn (Request $request): bool => $request->is('api/*') || $request->expectsJson();

        // Business-rule failures are expected client errors, not incidents.
        $exceptions->dontReport([DomainException::class]);

        $exceptions->shouldRenderJsonWhen(fn (Request $request, Throwable $e): bool => $isApi($request));

        $exceptions->render(function (Throwable $e, Request $request) use ($isApi) {
            if (! $isApi($request)) {
                return null;
            }

            return app(ProblemRenderer::class)->render($e, $request);
        });
    })->create();
