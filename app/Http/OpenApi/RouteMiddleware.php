<?php

declare(strict_types=1);

namespace App\Http\OpenApi;

use Illuminate\Routing\Route;

final class RouteMiddleware
{
    /**
     * Whether the route runs the named middleware, with or without parameters
     * ("auth" matches "auth:sanctum,api-key").
     */
    public static function has(Route $route, string $name): bool
    {
        foreach ($route->gatherMiddleware() as $middleware) {
            $middleware = (string) $middleware;

            if ($middleware === $name || str_starts_with($middleware, $name.':')) {
                return true;
            }
        }

        return false;
    }
}
