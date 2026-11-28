<?php

declare(strict_types=1);

namespace App\Modules\Search\Infrastructure\Jobs;

use App\Modules\Search\Application\Indexing\SyncDocument;
use App\Modules\Search\Domain\SearchUnavailable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Brings one search document up to date. Safe to run any number of times,
 * in any order: it indexes the state at the moment it runs.
 *
 * While the engine is down, or another sync of the same document holds its
 * lock, the job puts itself back on the queue with a growing delay instead of
 * failing; after the last attempt it is logged, and the nightly rebuild
 * writes the document anyway.
 */
final class SyncSearchDocument implements ShouldQueue
{
    use Queueable;

    private const DELAYS = [5, 30, 120, 600, 1800];

    public int $tries = 6;

    public function __construct(
        public readonly string $index,
        public readonly string $tenantId,
        public readonly string $id,
    ) {}

    public function handle(SyncDocument $sync): void
    {
        try {
            $sync($this->index, $this->tenantId, $this->id);
        } catch (SearchUnavailable|LockTimeoutException $e) {
            $attempt = $this->attempts();

            if ($attempt >= $this->tries) {
                $this->fail($e);

                return;
            }

            Log::warning('Search document sync postponed.', $this->context() + ['attempt' => $attempt, 'reason' => $e->getMessage()]);
            $this->release(self::DELAYS[min($attempt, count(self::DELAYS)) - 1]);
        }
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('Search document could not be synced; the nightly rebuild will write it.', $this->context() + [
            'exception' => $exception?->getMessage(),
        ]);
    }

    /**
     * @return array<string, string>
     */
    private function context(): array
    {
        return ['index' => $this->index, 'tenant_id' => $this->tenantId, 'id' => $this->id];
    }
}
