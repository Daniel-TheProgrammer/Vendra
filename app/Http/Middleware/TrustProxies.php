<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Illuminate\Http\Middleware\TrustProxies as Middleware;

/**
 * Trusts the load balancers named by TRUSTED_PROXIES (config app.trusted_proxies),
 * so request->ip(), which rate limits and the audit trail use, is the client's
 * address rather than the balancer's. Read at request time, not at boot, so it
 * works with a cached configuration.
 */
final class TrustProxies extends Middleware
{
    /**
     * @return array<int, string>|string|null
     */
    protected function proxies()
    {
        $configured = config('app.trusted_proxies');

        if (! is_string($configured) || trim($configured) === '') {
            return parent::proxies();
        }

        return trim($configured) === '*'
            ? '*'
            : array_values(array_filter(array_map(trim(...), explode(',', $configured))));
    }
}
