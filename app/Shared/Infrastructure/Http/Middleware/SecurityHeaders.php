<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Http\Middleware;

use Closure;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Security headers on every response, whatever serves it (docs/api-conventions.md).
 *
 * The API returns data, never pages, so nothing in a response may be framed,
 * sniffed into another type, or run as a document. HSTS is sent on HTTPS
 * requests only (behind a TLS-terminating balancer that means TRUSTED_PROXIES
 * is set), and the X-Powered-By banner never leaves.
 */
final readonly class SecurityHeaders
{
    public function __construct(
        private Config $config,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $headers = $response->headers;

        $headers->set('X-Content-Type-Options', 'nosniff');
        $headers->set('X-Frame-Options', 'DENY');
        $headers->set('Referrer-Policy', 'no-referrer');
        $headers->set('Cross-Origin-Resource-Policy', 'same-site');

        // A page (the API docs) brings its own policy.
        if (! $headers->has('Content-Security-Policy')) {
            $headers->set('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'");
        }

        $maxAge = $this->config->integer('api.hsts_max_age', 31_536_000);

        if ($request->isSecure() && $maxAge > 0) {
            $headers->set('Strict-Transport-Security', sprintf('max-age=%d; includeSubDomains', $maxAge));
        }

        $headers->remove('X-Powered-By');
        header_remove('X-Powered-By');

        return $response;
    }
}
