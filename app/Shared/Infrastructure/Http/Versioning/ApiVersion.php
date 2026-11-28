<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Http\Versioning;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Marks the request with the API version its route belongs to
 * (ADR 0013). Added by ModuleServiceProvider to every versioned route group,
 * so links the API builds (VersionedRoute) stay within the client's version.
 */
final class ApiVersion
{
    public const ATTRIBUTE = 'api_version';

    public function handle(Request $request, Closure $next, string $version): Response
    {
        $request->attributes->set(self::ATTRIBUTE, $version);

        return $next($request);
    }

    public static function of(Request $request): string
    {
        $version = $request->attributes->get(self::ATTRIBUTE);

        return is_string($version) ? $version : 'v1';
    }
}
