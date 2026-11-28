<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * ETags and 304s for successful GETs (docs/api-conventions.md).
 *
 * A response without an ETag gets a weak one derived from its body, and a
 * client that already holds it gets 304 Not Modified with no body. Tenant data
 * is private, so it is only ever cached by the client itself.
 *
 * Responses marked no-store (secrets, signed download links) are left alone.
 * Responses that carry a version ETag (products, orders, payments...) keep it
 * untouched: it is the token for If-Match on writes. It does not cover every
 * part of the representation (a product's stock moves without a new version),
 * so it never answers If-None-Match with a 304.
 */
final class ConditionalGet
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $request->isMethodCacheable()
            || $response->getStatusCode() !== Response::HTTP_OK
            || $response instanceof StreamedResponse
            || $response instanceof BinaryFileResponse
            || $response->headers->has('ETag')
            // Secrets and signed links: kept out of every cache, validators included.
            || $response->headers->hasCacheControlDirective('no-store')) {
            return $response;
        }

        $content = $response->getContent();

        if ($content === false) {
            return $response;
        }

        $response->setEtag(hash('xxh128', $content), weak: true);
        $response->headers->addCacheControlDirective('private');
        $response->headers->addCacheControlDirective('no-cache');
        $response->isNotModified($request);

        return $response;
    }
}
