<?php

declare(strict_types=1);

namespace App\Modules\Search\Infrastructure\Meilisearch;

use App\Modules\Search\Domain\SearchUnavailable;
use App\Shared\Application\Clock\Clock;
use Illuminate\Contracts\Cache\Repository as Cache;
use Meilisearch\Client;
use Meilisearch\Exceptions\ApiException;
use Meilisearch\Exceptions\ExceptionInterface;

/**
 * Searches never run with the admin key. Each runs with a tenant token: a
 * JWT, signed with a search-only key, whose search rules make Meilisearch
 * itself add "tenant_id = <tenant>" to every query on our indexes. Even a
 * query built wrongly here could not read another tenant's documents; this
 * is the search counterpart of row-level security (ADR 0004, ADR 0011).
 */
final readonly class TenantTokens
{
    /**
     * @param  list<string>  $indexes  the full (prefixed) names of every index
     */
    public function __construct(
        private Client $admin,
        private Cache $cache,
        private Clock $clock,
        private string $searchKeyUid,
        private string $prefix,
        private array $indexes,
        private int $ttlSeconds,
    ) {}

    public function for(string $tenantId): string
    {
        $rule = ['filter' => 'tenant_id = '.FilterExpression::literal($tenantId)];
        $rules = array_fill_keys($this->indexes, $rule);

        try {
            return $this->admin->generateTenantToken($this->searchKeyUid, $rules, [
                'apiKey' => $this->searchKey(),
                'expiresAt' => $this->clock->now()->addSeconds($this->ttlSeconds)->toDateTimeImmutable(),
            ]);
        } catch (ExceptionInterface $e) {
            throw SearchUnavailable::because('cannot sign a search token', $e);
        }
    }

    /**
     * Creates the search-only key that tokens are signed with, if it does
     * not exist yet. Its uid is fixed by configuration, so every app server
     * signs with the same key.
     *
     * @throws ExceptionInterface
     */
    public function ensureSearchKey(): void
    {
        try {
            $this->admin->getKey($this->searchKeyUid);
        } catch (ApiException $e) {
            if ($e->httpStatus !== 404) {
                throw $e;
            }

            $this->admin->createKey([
                'uid' => $this->searchKeyUid,
                'name' => 'vendra-tenant-search',
                'description' => 'Parent of the tenant tokens Vendra searches with. Search only.',
                'actions' => ['search'],
                'indexes' => [$this->prefix.'*'],
                'expiresAt' => null,
            ]);
        }

        $this->cache->forget($this->cacheKey());
    }

    private function searchKey(): string
    {
        $key = $this->cache->remember($this->cacheKey(), 3600, function (): string {
            try {
                return (string) $this->admin->getKey($this->searchKeyUid)->getKey();
            } catch (ApiException $e) {
                throw SearchUnavailable::because($e->httpStatus === 404 ? 'the search key is missing; run search:configure' : 'cannot read the search key', $e);
            }
        });

        return is_string($key) ? $key : throw SearchUnavailable::because('the cached search key is unreadable');
    }

    private function cacheKey(): string
    {
        return 'search:meilisearch-key:'.$this->searchKeyUid;
    }
}
