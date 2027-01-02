<?php

declare(strict_types=1);

namespace App\Modules\Search\Infrastructure\Meilisearch;

use App\Modules\Search\Application\Engine\Filter;
use App\Modules\Search\Application\Engine\SearchEngine;
use App\Modules\Search\Application\Engine\SearchRequest;
use App\Modules\Search\Application\Engine\SearchResult;
use App\Modules\Search\Domain\SearchUnavailable;
use Closure;
use Meilisearch\Client;
use Meilisearch\Exceptions\ApiException;
use Meilisearch\Exceptions\ExceptionInterface;
use Psr\Http\Client\ClientInterface;

/**
 * Meilisearch behind the SearchEngine port.
 *
 * Writes go through the admin client and are queued by Meilisearch, which
 * applies them in order; their task ids are kept so wait() can confirm them.
 * Searches go through a client holding a tenant token (TenantTokens), never
 * the admin key.
 */
final class MeilisearchEngine implements SearchEngine
{
    private const WAIT_TIMEOUT_MS = 60_000;

    private const MAX_TRACKED_TASKS = 1000;

    /** @var list<int> */
    private array $pendingTasks = [];

    public function __construct(
        private readonly Client $admin,
        private readonly TenantTokens $tokens,
        private readonly ClientInterface $http,
        private readonly string $host,
        private readonly string $prefix,
    ) {}

    public function upsert(string $index, array $documents): void
    {
        if ($documents === []) {
            return;
        }

        $this->write('index documents', fn (): mixed => $this->admin->index($this->name($index))->addDocuments($documents, 'id'));
    }

    public function delete(string $index, array $ids): void
    {
        if ($ids === []) {
            return;
        }

        $this->write('delete documents', fn (): mixed => $this->admin->index($this->name($index))->deleteDocuments($ids));
    }

    public function deleteIndexedBefore(string $index, string $tenantId, int $indexedAtMs): void
    {
        $filter = FilterExpression::of([Filter::equals('tenant_id', $tenantId), Filter::lessThan('indexed_at', $indexedAtMs)]);

        $this->write('delete stale documents', fn (): mixed => $this->admin->index($this->name($index))->deleteDocuments(['filter' => $filter]));
    }

    public function search(string $index, SearchRequest $request): SearchResult
    {
        $client = new Client($this->host, $this->tokens->for($request->tenantId), $this->http);
        $params = [
            // The token restricts the search to the tenant as well; this
            // filter keeps the query itself correct without relying on it.
            'filter' => FilterExpression::of($request->scopedFilters()),
            // Every query word must match. The default drops trailing words
            // when too few documents match, so "CUP-1200" would also find
            // CUP-1201 on "cup" alone: wrong for a search that finds records.
            'matchingStrategy' => 'all',
            'page' => $request->page,
            'hitsPerPage' => $request->perPage,
            'attributesToRetrieve' => $request->retrieve,
        ];

        if ($request->facets !== []) {
            $params['facets'] = $request->facets;
        }

        if ($request->sort !== []) {
            $params['sort'] = $request->sort;
        }

        try {
            $result = $client->index($this->name($index))->search($request->query, $params);
        } catch (ExceptionInterface $e) {
            throw SearchUnavailable::because('the search failed', $e);
        }

        if (! $result instanceof \Meilisearch\Search\SearchResult) {
            throw SearchUnavailable::because('unexpected search response');
        }

        /** @var list<array<string, mixed>> $hits */
        $hits = array_values($result->getHits());
        /** @var array<string, array<string, int>> $facets */
        $facets = $result->getFacetDistribution();

        return new SearchResult(
            hits: $hits,
            totalHits: $result->getTotalHits() ?? count($hits),
            page: $result->getPage() ?? $request->page,
            perPage: $result->getHitsPerPage() ?? $request->perPage,
            facets: $facets,
            processingTimeMs: $result->getProcessingTimeMs(),
        );
    }

    public function configure(string $index, array $settings): void
    {
        $name = $this->name($index);

        try {
            $this->tokens->ensureSearchKey();

            try {
                $this->admin->getIndex($name);
            } catch (ApiException $e) {
                if ($e->httpStatus !== 404) {
                    throw $e;
                }

                $this->track($this->admin->createIndex($name, ['primaryKey' => 'id']));
            }

            $this->track($this->admin->index($name)->updateSettings($settings));
        } catch (ExceptionInterface $e) {
            throw SearchUnavailable::because('cannot configure index '.$name, $e);
        }

        $this->wait();
    }

    public function wait(): void
    {
        $tasks = $this->pendingTasks;
        $this->pendingTasks = [];

        if ($tasks === []) {
            return;
        }

        try {
            $results = $this->admin->waitForTasks($tasks, self::WAIT_TIMEOUT_MS);
        } catch (ExceptionInterface $e) {
            throw SearchUnavailable::because('timed out waiting for the index', $e);
        }

        foreach ($results as $task) {
            if (is_array($task) && ($task['status'] ?? null) !== 'succeeded') {
                $error = is_array($task['error'] ?? null) ? json_encode($task['error']) : 'unknown error';

                throw SearchUnavailable::because(sprintf('task %s %s: %s', $task['uid'] ?? '?', $task['status'] ?? '?', $error));
            }
        }
    }

    /**
     * Drops an index. Not part of the port: used by tests and operators.
     */
    public function drop(string $index): void
    {
        try {
            $this->track($this->admin->deleteIndex($this->name($index)));
        } catch (ExceptionInterface $e) {
            throw SearchUnavailable::because('cannot drop index', $e);
        }
    }

    private function name(string $index): string
    {
        return $this->prefix.$index;
    }

    /**
     * @param  Closure(): mixed  $operation
     */
    private function write(string $what, Closure $operation): void
    {
        try {
            $this->track($operation());
        } catch (ExceptionInterface $e) {
            throw SearchUnavailable::because('cannot '.$what, $e);
        }
    }

    private function track(mixed $task): void
    {
        if (is_array($task) && is_int($task['taskUid'] ?? null)) {
            $this->pendingTasks[] = $task['taskUid'];
            // A long-running worker that never waits must not grow without
            // bound; tasks this old have long been applied.
            $this->pendingTasks = array_slice($this->pendingTasks, -self::MAX_TRACKED_TASKS);
        }
    }
}
