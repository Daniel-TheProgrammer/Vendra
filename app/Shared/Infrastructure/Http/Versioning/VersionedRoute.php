<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Http\Versioning;

use Illuminate\Http\Request;

/**
 * URLs to API routes in the version the current request speaks: a v2 client
 * creating an order is sent to the v2 order, never the v1 one.
 */
final class VersionedRoute
{
    /**
     * @param  string  $name  the route name without its version, e.g. "orders.show"
     * @param  array<string, mixed>  $parameters
     */
    public static function url(string $name, array $parameters = [], ?Request $request = null): string
    {
        $request ??= request();

        return route(sprintf('api.%s.%s', ApiVersion::of($request), $name), $parameters);
    }
}
