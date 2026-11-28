<?php

declare(strict_types=1);

namespace App\Modules\Search\Database\Seeders;

use App\Modules\Tenancy\Application\Actions\CreateTenant;
use App\Modules\Tenancy\Application\Commands\CreateTenantCommand;
use App\Modules\Tenancy\Application\Queries\FindTenant;
use App\Shared\Tenancy\TenantContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Seeder;

/**
 * A tenant with many products, to time search:rebuild (docs/search.md):
 *
 *   BENCHMARK_PRODUCTS=100000 php artisan db:seed --class="App\Modules\Search\Database\Seeders\SearchBenchmarkSeeder"
 *   php artisan search:rebuild --tenant=<printed id> --wait
 *
 * Rows are written in bulk with SQL, not through the use cases: what is
 * timed is the rebuild, not the seeding. Ids derive from the row number, so
 * running it again adds nothing.
 */
final class SearchBenchmarkSeeder extends Seeder
{
    private const SLUG = 'search-benchmark';

    private const BATCH = 10_000;

    public function run(CreateTenant $createTenant, FindTenant $findTenant, TenantContext $context, ConnectionInterface $db): void
    {
        $count = max(1, (int) (getenv('BENCHMARK_PRODUCTS') ?: 100_000));
        $tenantId = $findTenant(self::SLUG)->id ?? $createTenant(new CreateTenantCommand('Search benchmark', self::SLUG))->id;

        $context->runAs($tenantId, function () use ($db, $tenantId, $count): void {
            for ($from = 1; $from <= $count; $from += self::BATCH) {
                $to = min($count, $from + self::BATCH - 1);
                $db->transaction(fn () => $this->insertBatch($db, $tenantId, $from, $to));
                $this->command->getOutput()->write(sprintf("\r  %d / %d products", $to, $count));
            }
        });

        $this->command->newLine();
        $this->command->info(sprintf('Tenant %s ("%s") has %d benchmark products.', $tenantId, self::SLUG, $count));
    }

    private function insertBatch(ConnectionInterface $db, string $tenantId, int $from, int $to): void
    {
        $bindings = [$tenantId, $tenantId, $from, $to];

        $db->statement(<<<'SQL'
            INSERT INTO products (id, tenant_id, name, description, status, version, created_at, updated_at)
            SELECT md5(? || ':product:' || n)::uuid, ?,
                   initcap((ARRAY['ceramic', 'linen', 'steel', 'oak', 'wool'])[1 + n % 5]) || ' '
                       || (ARRAY['mug', 'apron', 'bottle', 'board', 'scarf', 'cup', 'tote'])[1 + n % 7] || ' ' || n,
                   'Seeded for the search rebuild benchmark.', 'active', 1, now(), now()
            FROM generate_series(?::int, ?::int) AS n
            ON CONFLICT DO NOTHING
            SQL, $bindings);

        $db->statement(<<<'SQL'
            INSERT INTO product_variants (id, tenant_id, product_id, sku, name, options, created_at, updated_at)
            SELECT md5(? || ':variant:' || n)::uuid, ?, md5(? || ':product:' || n)::uuid,
                   'BENCH-' || n, 'Default', '{"size": "M"}'::jsonb, now(), now()
            FROM generate_series(?::int, ?::int) AS n
            ON CONFLICT DO NOTHING
            SQL, [$tenantId, $tenantId, $tenantId, $from, $to]);

        $db->statement(<<<'SQL'
            INSERT INTO variant_prices (id, tenant_id, variant_id, currency, amount, created_at, updated_at)
            SELECT md5(? || ':price:' || n)::uuid, ?, md5(? || ':variant:' || n)::uuid,
                   'USD', 500 + n % 5000, now(), now()
            FROM generate_series(?::int, ?::int) AS n
            ON CONFLICT DO NOTHING
            SQL, [$tenantId, $tenantId, $tenantId, $from, $to]);
    }
}
