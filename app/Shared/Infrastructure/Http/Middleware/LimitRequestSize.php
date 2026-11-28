<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Http\Middleware;

use Closure;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * 413 for a request body larger than the route accepts
 * (docs/api-conventions.md): config api.max_body_kilobytes for every route in
 * the "api" group, or the kilobytes a route names when it replaces this
 * middleware, e.g. LimitRequestSize::class.':6144' for uploads.
 *
 * nginx caps bodies at 20 MB before PHP sees them; this is the per-route
 * limit, checked before anything parses the body.
 */
final readonly class LimitRequestSize
{
    public function __construct(
        private Config $config,
    ) {}

    public function handle(Request $request, Closure $next, ?string $kilobytes = null): Response
    {
        $limit = 1024 * ($kilobytes !== null ? (int) $kilobytes : $this->config->integer('api.max_body_kilobytes', 1024));
        $length = $request->headers->get('Content-Length');
        $size = is_numeric($length) ? (int) $length : strlen((string) $request->getContent());

        if ($size > $limit) {
            throw new HttpException(
                Response::HTTP_REQUEST_ENTITY_TOO_LARGE,
                sprintf('The request body is %d bytes; this endpoint accepts at most %d.', $size, $limit),
            );
        }

        return $next($request);
    }
}
