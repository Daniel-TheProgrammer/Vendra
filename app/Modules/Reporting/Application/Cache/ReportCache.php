<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Application\Cache;

use App\Shared\Infrastructure\Features\Feature;
use App\Shared\Infrastructure\Features\TenantFeatures;
use Closure;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Config\Repository as Config;

/**
 * Report responses, cached per tenant for a few minutes, for the tenants
 * that have the reporting_cache feature; for the others every report is
 * computed when asked for.
 *
 * Every key carries the tenant and the tenant's current generation. Busting
 * a tenant's reports increments the generation: every key it had is out of
 * reach at once, without scanning the store, and expires on its own. A
 * tenant's reports can never be served to another, nor busted by another.
 */
final readonly class ReportCache
{
    public function __construct(
        private Cache $cache,
        private Config $config,
        private TenantFeatures $features,
    ) {}

    /**
     * @template T
     *
     * @param  array<string, mixed>  $parameters
     * @param  Closure(): T  $compute
     * @return T
     */
    public function remember(string $tenantId, string $report, array $parameters, Closure $compute): mixed
    {
        if (! $this->features->active($tenantId, Feature::ReportingCache)) {
            return $compute();
        }

        ksort($parameters);
        $key = sprintf(
            'reports:%s:%d:%s:%s',
            $tenantId,
            $this->generation($tenantId),
            $report,
            hash('sha256', json_encode($parameters, JSON_THROW_ON_ERROR)),
        );

        /** @var T */
        return $this->cache->remember($key, $this->config->integer('reports.cache_seconds', 300), $compute);
    }

    public function bust(string $tenantId): void
    {
        $this->cache->increment($this->generationKey($tenantId));
    }

    private function generation(string $tenantId): int
    {
        $generation = $this->cache->get($this->generationKey($tenantId), 0);

        return is_numeric($generation) ? (int) $generation : 0;
    }

    private function generationKey(string $tenantId): string
    {
        return 'reports:'.$tenantId.':generation';
    }
}
