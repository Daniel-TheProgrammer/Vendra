<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Http\Versioning;

use App\Shared\Application\Clock\Clock;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\GoneHttpException;

/**
 * Tells clients an endpoint is going away (ADR 0013), from the list in
 * config api.deprecations, keyed by route name:
 *
 *   Deprecation: @1795996800                       (RFC 9745: since when)
 *   Sunset: Mon, 31 May 2027 00:00:00 GMT          (RFC 8594: until when)
 *   Link: <…/api/v2/tenant>; rel="successor-version"
 *
 * Calls are logged so the tenants still using it can be found and warned.
 * From the sunset on, the endpoint answers 410 Gone, naming its successor.
 */
final readonly class AnnounceDeprecation
{
    public function __construct(
        private Config $config,
        private Clock $clock,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $name = $request->route()?->getName();
        $deprecations = $this->config->get('api.deprecations', []);
        $deprecation = is_string($name) && is_array($deprecations) ? ($deprecations[$name] ?? null) : null;

        if (! is_array($deprecation)) {
            return $next($request);
        }

        $since = CarbonImmutable::parse((string) $deprecation['since'], 'UTC');
        $sunset = CarbonImmutable::parse((string) $deprecation['sunset'], 'UTC');
        $successor = isset($deprecation['successor']) && is_string($deprecation['successor']) ? url($deprecation['successor']) : null;

        if (! $this->clock->now()->isBefore($sunset)) {
            throw new GoneHttpException(sprintf(
                'This endpoint was retired on %s.%s',
                $sunset->toDateString(),
                $successor === null ? '' : ' Use '.$successor.' instead.',
            ));
        }

        Log::info('Deprecated endpoint called.', ['route' => $name, 'sunset' => $sunset->toDateString()]);

        $response = $next($request);
        $response->headers->set('Deprecation', '@'.$since->getTimestamp());
        $response->headers->set('Sunset', $sunset->toRfc7231String());

        if ($successor !== null) {
            $response->headers->set('Link', sprintf('<%s>; rel="successor-version"', $successor));
        }

        return $response;
    }
}
