<?php

declare(strict_types=1);

namespace Tests\Feature\Http;

use App\Modules\Identity\Domain\Permission;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Router;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Every route of the API, in every version, is accounted for: public on
 * purpose, or authenticated; and every route that acts inside a tenant either
 * checks a permission or is about the caller themselves. A new route that is
 * none of these fails here, before review (docs/security-checklist.md, API1
 * and API5).
 */
final class RouteSecurityTest extends TestCase
{
    /** Callable without credentials, and what protects them instead. */
    private const PUBLIC = [
        'auth.register' => 'creates the account; throttled per IP',
        'auth.login' => 'exchanges credentials for a token; throttled per address and IP, and per account',
        'auth.password.forgot' => 'mails a reset link; the same answer for unknown addresses; throttled',
        'auth.password.reset' => 'needs the token from the email; throttled',
        'auth.verification.verify' => 'a signed, expiring URL',
        'invitations.accept' => 'needs the invitation token; throttled',
        'webhooks.stripe' => 'every request is signed by Stripe with the tenant\'s secret',
    ];

    /** Signed in and in a tenant, no permission: they concern the caller, not the tenant's data. */
    private const ANY_MEMBER = [
        'me' => 'the caller\'s own profile',
        'me.features' => 'what the client may offer this member',
        'auth.logout' => 'ends the caller\'s own session',
        'auth.switch-tenant' => 'checks the caller\'s membership of the target tenant',
        'auth.tokens.index' => 'the caller\'s own tokens',
        'auth.tokens.store' => 'a token for the caller, in tenants they belong to',
        'auth.tokens.destroy' => 'the caller\'s own tokens only',
        'auth.verification.send' => 'the caller\'s own address',
    ];

    /**
     * @return array<string, Route> by name without its version prefix
     */
    private function apiRoutes(): array
    {
        $routes = [];

        foreach (Router::getRoutes()->getRoutes() as $route) {
            $name = (string) $route->getName();

            if (preg_match('/^api\.v\d+\.(.+)$/', $name, $match) === 1) {
                $routes[$name] = [$match[1], $route];
            } elseif (str_starts_with($name, 'test-helpers.')) {
                $routes[$name] = [$name, $route];
            }
        }

        self::assertNotEmpty($routes);

        return array_map(static fn (array $entry): Route => $entry[1], $routes);
    }

    private function unversioned(string $name): string
    {
        return (string) preg_replace('/^api\.v\d+\./', '', $name);
    }

    /**
     * @return list<string>
     */
    private function middleware(Route $route): array
    {
        return array_values(array_filter($route->gatherMiddleware(), is_string(...)));
    }

    private function authenticated(Route $route): bool
    {
        return array_filter($this->middleware($route), static fn (string $m): bool => str_starts_with($m, 'auth:')) !== [];
    }

    #[Test]
    public function every_route_is_authenticated_unless_it_is_public_on_purpose(): void
    {
        $public = [];

        foreach ($this->apiRoutes() as $name => $route) {
            if (! $this->authenticated($route)) {
                $public[$this->unversioned($name)] = true;
            }
        }

        self::assertEqualsCanonicalizing(
            array_keys(self::PUBLIC),
            array_keys($public),
            'A route without authentication must be listed in PUBLIC with what protects it; a listed one must exist.',
        );
    }

    #[Test]
    public function every_tenant_route_checks_a_permission_unless_it_concerns_only_the_caller(): void
    {
        $unchecked = [];

        foreach ($this->apiRoutes() as $name => $route) {
            $middleware = $this->middleware($route);

            if (! in_array('tenant', $middleware, true)) {
                continue;
            }

            $permissions = array_filter($middleware, static fn (string $m): bool => str_starts_with($m, 'permission:'));

            if ($permissions === []) {
                $unchecked[$this->unversioned($name)] = true;
            }

            foreach ($permissions as $permission) {
                self::assertNotNull(Permission::tryFrom(substr($permission, strlen('permission:'))), sprintf('%s checks an unknown permission: %s', $name, $permission));
            }
        }

        self::assertEqualsCanonicalizing(
            array_keys(self::ANY_MEMBER),
            array_keys($unchecked),
            'A tenant route without a permission check must be listed in ANY_MEMBER with why; a listed one must exist.',
        );
    }

    #[Test]
    public function every_authenticated_route_works_only_inside_a_tenant_or_on_the_caller(): void
    {
        foreach ($this->apiRoutes() as $name => $route) {
            if ($this->authenticated($route)) {
                self::assertTrue(
                    in_array('tenant', $this->middleware($route), true) || array_key_exists($this->unversioned($name), self::ANY_MEMBER),
                    sprintf('%s is authenticated but resolves no tenant: whose data does it act on?', $name),
                );
            }
        }
    }

    #[Test]
    public function without_credentials_every_protected_route_answers_401_and_nothing_else(): void
    {
        config(['rate_limits.enabled' => false]);

        foreach ($this->apiRoutes() as $name => $route) {
            if (! $this->authenticated($route)) {
                continue;
            }

            // A value each parameter's constraint accepts, so the route matches.
            $uri = (string) preg_replace_callback('/\{(\w+)\??\}/', static function (array $parameter) use ($route): string {
                $pattern = $route->wheres[$parameter[1]] ?? null;

                foreach (['01938f4e-7a5c-7f00-8a11-5b2d9e0c7a42', 'USD', '1', 'abc'] as $sample) {
                    if ($pattern === null || preg_match('/^'.$pattern.'$/', $sample) === 1) {
                        return $sample;
                    }
                }

                self::fail(sprintf('No sample value fits {%s} of %s.', $parameter[1], $route->uri()));
            }, $route->uri());
            $method = $route->methods()[0];

            $response = $this->json($method, '/'.$uri, [], ['Idempotency-Key' => 'route-security']);

            self::assertSame(401, $response->status(), sprintf('%s %s', $method, $uri));
            self::assertSame('application/problem+json', $response->headers->get('Content-Type'), $name);

            $this->forgetAuthenticatedUser();
        }
    }
}
