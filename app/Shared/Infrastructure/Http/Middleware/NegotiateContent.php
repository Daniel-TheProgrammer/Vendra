<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\AcceptHeader;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotAcceptableHttpException;

/**
 * 406 for a client that accepts nothing the route produces
 * (docs/api-conventions.md). In the "api" group every route produces JSON;
 * a route producing something else replaces this middleware with one that
 * names its media types, e.g. NegotiateContent::class.':text/csv'.
 *
 * Errors are Problem Details (JSON) whatever the client asked for.
 */
final class NegotiateContent
{
    private const JSON = ['application/json', 'application/problem+json'];

    public function handle(Request $request, Closure $next, string ...$produces): Response
    {
        $produces = $produces === [] ? self::JSON : array_values($produces);
        $accept = $request->attributes->get(ForceJsonResponse::ORIGINAL_ACCEPT);

        if (is_string($accept) && trim($accept) !== '' && ! $this->acceptsAny(AcceptHeader::fromString($accept), $produces)) {
            throw new NotAcceptableHttpException(sprintf('This endpoint produces %s.', implode(', ', $produces)));
        }

        return $next($request);
    }

    /**
     * @param  list<string>  $produces
     */
    private function acceptsAny(AcceptHeader $accept, array $produces): bool
    {
        foreach ($accept->all() as $item) {
            if ((float) $item->getQuality() <= 0.0) {
                continue;
            }

            [$type, $subtype] = array_pad(explode('/', strtolower($item->getValue()), 2), 2, '');

            foreach ($produces as $mediaType) {
                [$offeredType, $offeredSubtype] = explode('/', $mediaType, 2);

                if (($type === '*' || $type === $offeredType) && ($subtype === '*' || $subtype === $offeredSubtype)) {
                    return true;
                }
            }
        }

        return false;
    }
}
