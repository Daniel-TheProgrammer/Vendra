<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Http\Middleware;

use App\Shared\Infrastructure\RateLimiting\Bucket;
use App\Shared\Infrastructure\RateLimiting\Decision;
use App\Shared\Infrastructure\RateLimiting\RateLimiterUnavailable;
use App\Shared\Infrastructure\RateLimiting\RateLimitExceeded;
use App\Shared\Infrastructure\RateLimiting\TokenBuckets;
use Closure;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The abuse limit per client IP, first in the "api" group (docs/rate-limits.md).
 *
 * It costs a token to make a request without credentials, or one whose
 * credentials are rejected (401); authenticated traffic is governed by the
 * tenant's plan instead, so many tenants behind one NAT never share a limit.
 * Credentials can only be judged after authentication ran, so those
 * requests are charged on the way out, and turned into a 429 once the IP has
 * nothing left.
 *
 * Routes that authenticate their callers in their own way (signed provider
 * webhooks) opt out with withoutMiddleware().
 */
final readonly class ThrottleAnonymousClients
{
    public function __construct(
        private TokenBuckets $buckets,
        private Config $config,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! (bool) $this->config->get('rate_limits.enabled', true)) {
            return $next($request);
        }

        if ($request->headers->has('Authorization')) {
            $response = $next($request);

            if ($response->getStatusCode() === Response::HTTP_UNAUTHORIZED) {
                $this->charge($request);
            }

            return $response;
        }

        $decision = $this->charge($request);
        $response = $next($request);

        if ($decision instanceof Decision) {
            $response->headers->add($decision->headers());
        }

        return $response;
    }

    /**
     * @throws RateLimitExceeded
     */
    private function charge(Request $request): ?Decision
    {
        try {
            $decision = $this->buckets->take([$this->bucket($request)]);
        } catch (RateLimiterUnavailable $unavailable) {
            report($unavailable);

            return null;
        }

        if (! $decision->allowed) {
            throw new RateLimitExceeded($decision);
        }

        return $decision;
    }

    private function bucket(Request $request): Bucket
    {
        $perMinute = $this->config->get('rate_limits.anonymous.per_minute', 60);
        $burst = $this->config->get('rate_limits.anonymous.burst', 30);

        return Bucket::perMinute(
            'ip:'.($request->ip() ?? 'unknown'),
            'ip',
            is_numeric($perMinute) ? max(1, (int) $perMinute) : 60,
            is_numeric($burst) ? max(1, (int) $burst) : 30,
        );
    }
}
