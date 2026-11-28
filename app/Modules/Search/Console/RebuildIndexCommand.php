<?php

declare(strict_types=1);

namespace App\Modules\Search\Console;

use App\Modules\Search\Application\Engine\SearchEngine;
use App\Modules\Search\Application\Indexing\Indexers;
use App\Modules\Search\Application\Indexing\RebuildIndex;
use App\Modules\Search\Domain\SearchUnavailable;
use App\Modules\Tenancy\Application\Queries\AllTenantIds;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Writes search documents again from the database, the source of truth.
 * Nightly as a safety net for syncs that failed for good, and by hand after
 * a change to what documents contain or after restoring the engine.
 */
final class RebuildIndexCommand extends Command
{
    protected $signature = 'search:rebuild
        {--tenant=* : Only these tenants (default: all)}
        {--index=* : Only these indexes (default: all)}
        {--wait : Wait until the engine has applied every write, and include that in the timing}';

    protected $description = 'Rebuild search documents from the database, tenant by tenant, without taking search offline';

    public function handle(RebuildIndex $rebuild, Indexers $indexers, SearchEngine $engine, AllTenantIds $allTenants): int
    {
        /** @var list<string> $indexes */
        $indexes = $this->option('index') ?: $indexers->names();
        /** @var list<string> $tenants */
        $tenants = $this->option('tenant');
        $started = hrtime(true);
        $totals = array_fill_keys($indexes, 0);
        $tenantCount = 0;

        try {
            foreach ($indexes as $index) {
                $indexers->get($index);
            }

            foreach ($tenants === [] ? $allTenants() : $tenants as $tenantId) {
                $tenantCount++;

                foreach ($indexes as $index) {
                    $totals[$index] += $rebuild($index, $tenantId);
                }
            }

            if ((bool) $this->option('wait')) {
                $engine->wait();
            }
        } catch (InvalidArgumentException|SearchUnavailable $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $seconds = (hrtime(true) - $started) / 1e9;

        foreach ($totals as $index => $count) {
            $this->components->twoColumnDetail($index, sprintf('%d documents', $count));
        }

        $this->components->info(sprintf(
            '%d tenant(s) rebuilt in %.1f s%s.',
            $tenantCount,
            $seconds,
            (bool) $this->option('wait') ? ', writes applied' : ', writes queued in the engine',
        ));

        return self::SUCCESS;
    }
}
