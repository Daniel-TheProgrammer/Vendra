<?php

declare(strict_types=1);

namespace App\Modules\Search\Tests\Integration;

use App\Modules\Search\Application\Engine\Filter;
use App\Modules\Search\Application\Engine\SearchEngine;
use App\Modules\Search\Application\Engine\SearchRequest;
use App\Modules\Search\Infrastructure\Meilisearch\MeilisearchEngine;
use App\Modules\Search\Infrastructure\Meilisearch\TenantTokens;
use App\Modules\Tenancy\Infrastructure\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Meilisearch\Client;
use Meilisearch\Exceptions\ExceptionInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Throwable;

/**
 * Against a real Meilisearch (the Compose service locally, a service
 * container in CI). Each test gets its own index prefix and search key, and
 * removes them afterwards.
 */
#[Group('database')]
#[Group('meilisearch')]
final class MeilisearchSearchTest extends TestCase
{
    use RefreshDatabase;

    private const TENANT_A = '0195d5a8-aaaa-7000-8000-00000000000a';

    private const TENANT_B = '0195d5a8-bbbb-7000-8000-00000000000b';

    private MeilisearchEngine $engine;

    private Client $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $prefix = 'test_'.Str::lower(Str::random(8)).'_';
        $keyUid = (string) Str::uuid();

        config([
            'search.engine' => 'meilisearch',
            'search.prefix' => $prefix,
            'search.meilisearch.search_key_uid' => $keyUid,
        ]);

        foreach ([SearchEngine::class, MeilisearchEngine::class, TenantTokens::class, Client::class] as $abstract) {
            $this->app->forgetInstance($abstract);
        }

        $this->admin = $this->app->make(Client::class);

        try {
            $this->admin->health();
        } catch (Throwable $e) {
            self::fail(sprintf('Meilisearch is not reachable at %s (%s). It is part of the Compose stack and of CI.', config('search.meilisearch.host'), $e->getMessage()));
        }

        $this->runArtisan('search:configure')->assertSuccessful();
        $this->engine = $this->app->make(MeilisearchEngine::class);

        $this->beforeApplicationDestroyed(function () use ($keyUid): void {
            try {
                $this->engine->drop('products');
                $this->engine->drop('orders');
                $this->engine->wait();
                $this->admin->deleteKey($keyUid);
            } catch (ExceptionInterface) {
                // Best effort: a leftover test index harms nothing.
            }
        });
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    private function product(string $id, string $tenantId, string $name, array $fields = []): array
    {
        return [
            'id' => $id,
            'tenant_id' => $tenantId,
            'name' => $name,
            'status' => 'active',
            'skus' => [],
            'currencies' => ['USD'],
            'indexed_at' => 1_000,
            ...$fields,
        ];
    }

    private function seedBothTenants(): void
    {
        $this->engine->upsert('products', [
            $this->product('a1', self::TENANT_A, 'Ceramic mug'),
            $this->product('a2', self::TENANT_A, 'Steel bottle', ['status' => 'draft']),
            $this->product('b1', self::TENANT_B, 'Ceramic mug'),
            $this->product('b2', self::TENANT_B, 'Secret mug of tenant B', ['status' => 'draft']),
        ]);
        $this->engine->wait();
    }

    /**
     * @param  list<Filter>  $filters
     * @return list<string>
     */
    private function ids(string $tenantId, string $query, array $filters = []): array
    {
        $hits = $this->engine->search('products', new SearchRequest($tenantId, $query, $filters))->hits;
        $ids = array_column($hits, 'id');
        sort($ids);

        return $ids;
    }

    #[Test]
    public function a_tenant_never_receives_another_tenants_documents_even_with_crafted_filter_values(): void
    {
        $this->seedBothTenants();

        self::assertSame(['a1', 'a2'], $this->ids(self::TENANT_A, ''));
        self::assertSame(['a1'], $this->ids(self::TENANT_A, 'mug'));
        self::assertSame(['b1', 'b2'], $this->ids(self::TENANT_B, 'mug'));

        $crafted = [
            'active" OR tenant_id = "'.self::TENANT_B,
            'active\\" OR tenant_id = \\"'.self::TENANT_B,
            '") OR (tenant_id EXISTS',
            "active' OR tenant_id = '".self::TENANT_B,
            'draft" OR status = "draft',
        ];

        foreach ($crafted as $value) {
            foreach ([Filter::equals('status', $value), Filter::in('status', ['active', $value])] as $filter) {
                $ids = $this->ids(self::TENANT_A, '', [$filter]);
                self::assertSame([], array_values(array_filter($ids, static fn (string $id): bool => str_starts_with($id, 'b'))), 'Leaked with: '.$value);
            }
        }

        // The query string is text to match, never part of the filter.
        self::assertSame([], $this->ids(self::TENANT_A, '" OR tenant_id = "'.self::TENANT_B.'" secret'));
    }

    #[Test]
    public function the_tenant_token_alone_confines_a_search_to_its_tenant(): void
    {
        $this->seedBothTenants();

        // Searching with nothing but the token, and asking for tenant B outright.
        $asTenantA = new Client((string) config('search.meilisearch.host'), $this->app->make(TenantTokens::class)->for(self::TENANT_A));
        $index = $asTenantA->index(config('search.prefix').'products');

        self::assertSame(0, $index->search('', ['filter' => 'tenant_id = "'.self::TENANT_B.'"'])->getHitsCount());
        $own = array_column($index->search('')->getHits(), 'id');
        sort($own);
        self::assertSame(['a1', 'a2'], $own);

        // The token cannot write or administer anything.
        $this->expectException(ExceptionInterface::class);
        $index->addDocuments([$this->product('x1', self::TENANT_A, 'Injected')]);
    }

    #[Test]
    public function names_tolerate_typos_but_skus_and_order_numbers_match_exactly(): void
    {
        $this->engine->upsert('products', [
            $this->product('p1', self::TENANT_A, 'Ceramic espresso cup', ['skus' => ['CUP-1200']]),
            $this->product('p2', self::TENANT_A, 'Glass tumbler', ['skus' => ['CUP-1201']]),
        ]);
        $this->engine->upsert('orders', [[
            'id' => 'o1', 'tenant_id' => self::TENANT_A, 'number' => 1042, 'reference' => '1042', 'status' => 'paid',
            'currency' => 'USD', 'customer_email' => 'ada@example.com', 'placed_at' => 1_700_000_000, 'indexed_at' => 1_000,
        ]]);
        $this->engine->wait();

        self::assertSame(['p1'], $this->ids(self::TENANT_A, 'ceramik espreso'));
        self::assertSame(['p1'], $this->ids(self::TENANT_A, 'CUP-1200'));
        self::assertSame(['p2'], $this->ids(self::TENANT_A, 'CUP-1201'));

        $orders = fn (string $query): int => $this->engine->search('orders', new SearchRequest(self::TENANT_A, $query))->totalHits;
        self::assertSame(1, $orders('1042'));
        self::assertSame(0, $orders('1043'));
        self::assertSame(1, $orders('ada@example.com'));
        self::assertSame(0, $orders('adda@example.com'));
    }

    #[Test]
    public function facets_count_within_the_tenant_only(): void
    {
        $this->seedBothTenants();

        $result = $this->engine->search('products', new SearchRequest(self::TENANT_A, '', facets: ['status']));

        self::assertSame(['active' => 1, 'draft' => 1], $result->facets['status']);
        self::assertSame(2, $result->totalHits);
    }

    #[Test]
    public function settings_are_applied_once_per_version_and_drift_is_refused(): void
    {
        $this->runArtisan('search:configure')->expectsOutputToContain('up to date (v1)')->assertSuccessful();

        config(['search.indexes.products.settings.sortableAttributes' => ['name', 'updated_at', 'version']]);
        $this->runArtisan('search:configure')->expectsOutputToContain('changed but its version is still 1')->assertFailed();

        config(['search.indexes.products.version' => 2]);
        $this->runArtisan('search:configure')->expectsOutputToContain('applied v2')->assertSuccessful();

        $settings = $this->admin->index(config('search.prefix').'products')->getSettings();
        self::assertEqualsCanonicalizing(['name', 'updated_at', 'version'], $settings['sortableAttributes']);
        self::assertSame(['oneTypo' => 5, 'twoTypos' => 9], $settings['typoTolerance']['minWordSizeForTypos']);

        config(['search.indexes.products.version' => 1]);
        $this->runArtisan('search:configure')->expectsOutputToContain('newer than the v1')->assertFailed();
    }

    #[Test]
    public function products_saved_through_the_api_are_searchable_and_a_rebuild_sweeps_stale_documents(): void
    {
        $tenant = Tenant::factory()->create();
        $this->actingAsMember($tenant);

        $id = $this->postJson('/api/v1/products', [
            'name' => 'Linen apron',
            'status' => 'active',
            'variants' => [['sku' => 'APR-1', 'prices' => [['currency' => 'EUR', 'amount' => '30']]]],
        ])->assertCreated()->json('data.id');

        $this->engine->upsert('products', [
            $this->product('stale', $tenant->id, 'Linen apron (deleted)'),
            $this->product('kept', self::TENANT_B, 'Linen apron of another tenant'),
        ]);
        $this->engine->wait();

        $this->getJson('/api/v1/search/products?q=linen&currency=EUR')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $id)
            ->assertJsonPath('meta.facets.currencies', ['EUR' => 1]);
        $this->getJson('/api/v1/search/products?q=linen')->assertJsonPath('meta.total', 2);

        $this->runArtisan('search:rebuild', ['--tenant' => [$tenant->id], '--wait' => true])->assertSuccessful();

        $this->getJson('/api/v1/search/products?q=linen')->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $id);
        self::assertSame(['kept'], $this->ids(self::TENANT_B, 'linen'));
    }
}
