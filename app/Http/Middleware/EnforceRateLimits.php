<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Modules\Identity\Application\Queries\ApiKeyLimit;
use App\Modules\Identity\Application\Queries\ApiKeyRateLimit;
use App\Modules\Tenancy\Application\Queries\TenantSnapshot;
use App\Shared\Infrastructure\RateLimiting\Bucket;
use App\Shared\Infrastructure\RateLimiting\RateLimiterUnavailable;
use App\Shared\Infrastructure\RateLimiting\RateLimitExceeded;
use App\Shared\Infrastructure\RateLimiting\TokenBuckets;
use Closure;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Http\Request;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Per-tenant plan limits, and per-API-key limits within them
 * (docs/rate-limits.md). Part of the "tenant" middleware group, right after
 * ResolveTenant: the tenant and the principal are known, nothing else has run.
 *
 * Every response carries the RateLimit-* headers of the bucket that binds;
 * a refused request gets a 429 problem with Retry-After.
 */
final readonly class EnforceRateLimits
{
    public function __construct(
        private TokenBuckets $buckets,
        private ApiKeyRateLimit $apiKeyLimit,
        private Config $config,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! (bool) $this->config->get('rate_limits.enabled', true)) {
            return $next($request);
        }

        $tenant = $request->attributes->get(ResolveTenant::ATTRIBUTE);

        if (! $tenant instanceof TenantSnapshot) {
            throw new LogicException('EnforceRateLimits must run after ResolveTenant.');
        }

        $buckets = [Bucket::perMinute('tenant:'.$tenant->id, 'tenant', $tenant->plan->requestsPerMinute(), $tenant->plan->burst())];
        $apiKey = ($this->apiKeyLimit)($request->user());

        if ($apiKey instanceof ApiKeyLimit) {
            $buckets[] = $this->apiKeyBucket($apiKey, $tenant);
        }

        try {
            $decision = $this->buckets->take($buckets);
        } catch (RateLimiterUnavailable $unavailable) {
            report($unavailable);

            return $next($request);
        }

        if (! $decision->allowed) {
            throw new RateLimitExceeded($decision);
        }

        $response = $next($request);
        $response->headers->add($decision->headers());

        return $response;
    }

    /**
     * Its own limit if it has one, otherwise a share of the plan; never more
     * than the plan, which would be meaningless.
     */
    private function apiKeyBucket(ApiKeyLimit $key, TenantSnapshot $tenant): Bucket
    {
        $plan = $tenant->plan->requestsPerMinute();
        $share = $this->config->get('rate_limits.api_key_default_share', 0.5);
        $default = (int) ceil($plan * (is_numeric($share) ? (float) $share : 0.5));
        $perMinute = max(1, min($plan, $key->requestsPerMinute ?? $default));

        return Bucket::perMinute('api-key:'.$key->apiKeyId, 'api_key', $perMinute, min($tenant->plan->burst(), $perMinute));
    }
}
