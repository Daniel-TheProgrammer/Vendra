<?php

declare(strict_types=1);

namespace App\Modules\Search\Tests\Feature;

use App\Modules\Catalog\Application\Actions\AdjustStock;
use App\Modules\Catalog\Application\Commands\AdjustStockCommand;
use App\Modules\Catalog\Domain\AdjustmentReason;
use App\Modules\Identity\Domain\ApiScope;
use App\Modules\Identity\Domain\MembershipRole;
use App\Modules\Orders\Application\Actions\RequestPayment;
use App\Modules\Search\Application\Engine\SearchEngine;
use App\Modules\Search\Application\Engine\SearchRequest;
use App\Modules\Search\Application\Engine\SearchResult;
use App\Modules\Search\Domain\SearchUnavailable;
use App\Modules\Search\Infrastructure\Jobs\SyncSearchDocument;
use App\Modules\Search\Infrastructure\Memory\InMemorySearchEngine;
use App\Modules\Tenancy\Infrastructure\Models\Tenant;
use App\Shared\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\IssuesApiKeys;
use Tests\TestCase;

/**
 * The search API and the indexing behind it, on the in-process engine.
 * Meilisearch itself (typo tolerance, tenant tokens) is covered by
 * MeilisearchSearchTest.
 */
#[Group('database')]
final class SearchApiTest extends TestCase
{
    use IssuesApiKeys;
    use RefreshDatabase;

    private Tenant $tenant;

    private InMemorySearchEngine $engine;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create();
        $this->engine = $this->app->make(InMemorySearchEngine::class);
        $this->actingAsMember($this->tenant);
    }

    /**
     * @param  list<array{sku: string, name?: string, prices?: list<array{currency: string, amount: string}>}>  $variants
     */
    private function product(string $name, array $variants, string $status = 'active', ?string $description = null): string
    {
        return $this->postJson('/api/v1/products', [
            'name' => $name,
            'description' => $description,
            'status' => $status,
            'variants' => array_map(static fn (array $variant): array => $variant + ['prices' => [['currency' => 'USD', 'amount' => '10']]], $variants),
        ])->assertCreated()->json('data.id');
    }

    private function order(string $variantId, string $email, string $currency = 'USD'): string
    {
        return $this->postJson('/api/v1/orders', [
            'currency' => $currency,
            'customer' => ['email' => $email, 'name' => 'Ada Lovelace'],
            'lines' => [['variant_id' => $variantId, 'quantity' => 1]],
        ])->assertCreated()->json('data.id');
    }

    private function stockedVariant(string $sku, string $currency = 'USD'): string
    {
        $product = $this->postJson('/api/v1/products', [
            'name' => 'Stocked '.$sku,
            'status' => 'active',
            'variants' => [['sku' => $sku, 'prices' => [['currency' => $currency, 'amount' => '25']]]],
        ])->assertCreated();
        $variant = $product->json('data.variants.0.id');

        $this->app->make(TenantContext::class)->runAs($this->tenant->id, fn () => $this->app->make(AdjustStock::class)(new AdjustStockCommand($variant, 100, AdjustmentReason::Received)));

        return $variant;
    }

    /**
     * @return array<string, mixed>
     */
    private function indexed(string $index, string $id): array
    {
        foreach ($this->engine->documents($index) as $document) {
            if ($document['id'] === $id) {
                return $document;
            }
        }

        self::fail(sprintf('No "%s" document %s.', $index, $id));
    }

    #[Test]
    public function products_are_indexed_as_they_change_and_found_by_name_sku_and_variant(): void
    {
        $mug = $this->product('Ceramic Mug', [['sku' => 'MUG-BLUE', 'name' => 'Blue'], ['sku' => 'mug-red', 'name' => 'Red']], description: 'Holds 350 ml.');
        $this->product('Steel Bottle', [['sku' => 'BOT-1']]);

        $document = $this->indexed('products', $mug);
        self::assertSame($this->tenant->id, $document['tenant_id']);
        self::assertSame(['MUG-BLUE', 'MUG-RED'], $document['skus']);
        self::assertSame(['Blue', 'Red'], $document['variant_names']);
        self::assertSame(['USD'], $document['currencies']);

        $this->getJson('/api/v1/search/products?q=mug')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $mug)
            ->assertJsonPath('data.0.name', 'Ceramic Mug')
            ->assertJsonMissingPath('data.0.tenant_id')
            ->assertJsonMissingPath('data.0.indexed_at')
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.query', 'mug');

        $this->getJson('/api/v1/search/products?q=bot-1')->assertJsonPath('data.0.name', 'Steel Bottle');
        $this->getJson('/api/v1/search/products?q=red')->assertJsonPath('data.0.id', $mug);
        $this->getJson('/api/v1/search/products?q=350')->assertJsonPath('data.0.id', $mug);

        $this->patchJson('/api/v1/products/'.$mug, ['name' => 'Stoneware Cup'], ['If-Match' => '"1"'])->assertOk();
        $this->getJson('/api/v1/search/products?q=stoneware')->assertJsonPath('data.0.id', $mug)->assertJsonPath('data.0.version', 2);
        $this->getJson('/api/v1/search/products?q=ceramic')->assertJsonCount(0, 'data');

        $this->postJson('/api/v1/products/'.$mug.'/archive')->assertOk();
        self::assertSame('archived', $this->indexed('products', $mug)['status']);
    }

    #[Test]
    public function product_facets_filter_and_count_by_status_and_currency(): void
    {
        $this->product('Mug USD', [['sku' => 'M-1']]);
        $euro = $this->product('Mug EUR', [['sku' => 'M-2', 'prices' => [['currency' => 'EUR', 'amount' => '9']]]]);
        $this->product('Mug draft', [['sku' => 'M-3']], status: 'draft');

        $this->getJson('/api/v1/search/products?q=mug')
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.facets.status', ['active' => 2, 'draft' => 1])
            ->assertJsonPath('meta.facets.currencies', ['EUR' => 1, 'USD' => 2]);

        $this->getJson('/api/v1/search/products?q=mug&currency=EUR')->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $euro);
        $this->getJson('/api/v1/search/products?q=mug&status=active,draft&currency=USD')->assertJsonPath('meta.total', 2);
        $this->getJson('/api/v1/search/products?q=mug&status=draft')->assertJsonPath('data.0.name', 'Mug draft');
    }

    #[Test]
    public function results_are_paged_and_sortable(): void
    {
        foreach (['Delta', 'Alpha', 'Charlie', 'Bravo', 'Echo'] as $n => $name) {
            $this->product($name.' mug', [['sku' => 'S-'.$n]]);
        }

        $this->getJson('/api/v1/search/products?q=mug&sort=name&per_page=2&page=2')
            ->assertJsonPath('meta.page', 2)
            ->assertJsonPath('meta.per_page', 2)
            ->assertJsonPath('meta.total', 5)
            ->assertJsonPath('meta.total_pages', 3)
            ->assertJsonPath('data.*.name', ['Charlie mug', 'Delta mug']);

        $this->getJson('/api/v1/search/products?q=mug&sort=-name&per_page=1')->assertJsonPath('data.0.name', 'Echo mug');
    }

    #[Test]
    public function orders_follow_their_status_and_are_found_by_number_customer_and_sku(): void
    {
        $variant = $this->stockedVariant('TEE-L');
        $order = $this->order($variant, 'ada@example.com');
        $other = $this->order($variant, 'grace@example.com');

        $document = $this->indexed('orders', $order);
        self::assertSame(['pending', '25.00', 2500, 'USD', ['TEE-L']], [$document['status'], $document['total'], $document['total_minor'], $document['currency'], $document['skus']]);

        $this->getJson('/api/v1/search/orders?q=ada@example.com')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $order)
            ->assertJsonPath('data.0.number', 1001)
            ->assertJsonPath('data.0.customer_name', 'Ada Lovelace');
        $this->getJson('/api/v1/search/orders?q=1002')->assertJsonPath('data.0.id', $other);
        $this->getJson('/api/v1/search/orders?q=tee-l')->assertJsonPath('meta.total', 2);

        // Every status change reaches the index, including the start of a payment.
        $this->app->make(TenantContext::class)->runAs($this->tenant->id, fn () => $this->app->make(RequestPayment::class)($order));
        self::assertSame('awaiting_payment', $this->indexed('orders', $order)['status']);

        $this->postJson('/api/v1/orders/'.$other.'/cancel')->assertOk();
        $this->getJson('/api/v1/search/orders?status=cancelled')->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $other);
        $this->getJson('/api/v1/search/orders')
            ->assertJsonPath('meta.facets.status', ['awaiting_payment' => 1, 'cancelled' => 1])
            ->assertJsonPath('meta.facets.currency', ['USD' => 2])
            // Without a query, newest first.
            ->assertJsonPath('data.*.id', [$other, $order]);
    }

    #[Test]
    public function orders_can_be_narrowed_to_when_they_were_placed(): void
    {
        $variant = $this->stockedVariant('CAP-1');
        $this->freezeClock(CarbonImmutable::parse('2026-11-01T10:00:00Z'));
        $early = $this->order($variant, 'early@example.com');
        $this->freezeClock(CarbonImmutable::parse('2026-11-20T10:00:00Z'));
        $late = $this->order($variant, 'late@example.com');

        $this->getJson('/api/v1/search/orders?placed_from=2026-11-10T00:00:00Z')->assertJsonPath('data.*.id', [$late]);
        $this->getJson('/api/v1/search/orders?placed_to=2026-11-10T00:00:00Z')
            ->assertJsonPath('data.*.id', [$early])
            ->assertJsonPath('data.0.placed_at', '2026-11-01T10:00:00Z');
    }

    #[Test]
    public function a_sync_indexes_the_current_state_however_often_and_late_it_runs(): void
    {
        $id = $this->product('Original name', [['sku' => 'IDEM-1']]);
        $this->patchJson('/api/v1/products/'.$id, ['name' => 'Renamed'], ['If-Match' => '"1"'])->assertOk();

        // A redelivered, late "created" event: the document stays current.
        SyncSearchDocument::dispatchSync('products', $this->tenant->id, $id);
        SyncSearchDocument::dispatchSync('products', $this->tenant->id, $id);

        self::assertSame(['Renamed', 2], [$this->indexed('products', $id)['name'], $this->indexed('products', $id)['version']]);
        self::assertCount(1, $this->engine->documents('products'));
    }

    #[Test]
    public function another_tenant_finds_nothing_and_permissions_follow_what_is_searched(): void
    {
        $this->product('Shared name mug', [['sku' => 'MINE-1']]);
        $variant = $this->stockedVariant('MINE-2');
        $this->order($variant, 'buyer@example.com');

        $other = Tenant::factory()->create();
        $this->actingAsMember($other);
        $this->getJson('/api/v1/search/products?q=mug')->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson('/api/v1/search/orders')->assertOk()->assertJsonPath('meta.total', 0);

        $this->actingAsMember($this->tenant, MembershipRole::ReadOnly);
        $this->getJson('/api/v1/search/products?q=mug')->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson('/api/v1/search/orders')->assertOk()->assertJsonPath('meta.total', 1);

        $this->actingAsApiKey($this->tenant, [ApiScope::CatalogRead]);
        $this->getJson('/api/v1/search/products?q=mug')->assertOk();
        $this->getJson('/api/v1/search/orders')->assertForbidden();

        $this->actingAsApiKey($this->tenant, [ApiScope::OrdersRead]);
        $this->getJson('/api/v1/search/orders')->assertOk();
        $this->getJson('/api/v1/search/products')->assertForbidden();
    }

    #[Test]
    public function only_known_facet_values_and_sorts_are_accepted(): void
    {
        $this->getJson('/api/v1/search/products?status=active,sold_out')
            ->assertUnprocessable()
            ->assertJsonPath('errors.status.0', '"sold_out" is not one of: draft, active, archived.');
        $this->getJson('/api/v1/search/orders?currency=usd')->assertUnprocessable();
        $this->getJson('/api/v1/search/orders?sort=tenant_id')->assertUnprocessable()->assertJsonValidationErrors('sort');
        $this->getJson('/api/v1/search/products?per_page=101')->assertUnprocessable();
        $this->getJson('/api/v1/search/products?q='.str_repeat('a', 201))->assertUnprocessable();
    }

    #[Test]
    public function an_unreachable_engine_answers_503_and_does_not_fail_the_change_that_was_indexed(): void
    {
        $this->app->instance(SearchEngine::class, new class implements SearchEngine
        {
            public function upsert(string $index, array $documents): void
            {
                throw SearchUnavailable::because('connection refused');
            }

            public function delete(string $index, array $ids): void
            {
                throw SearchUnavailable::because('connection refused');
            }

            public function deleteIndexedBefore(string $index, string $tenantId, int $indexedAtMs): void
            {
                throw SearchUnavailable::because('connection refused');
            }

            public function search(string $index, SearchRequest $request): SearchResult
            {
                throw SearchUnavailable::because('connection refused');
            }

            public function configure(string $index, array $settings): void {}

            public function wait(): void {}
        });

        $this->getJson('/api/v1/search/products?q=mug')
            ->assertStatus(503)
            ->assertHeader('Retry-After', '5')
            ->assertJsonPath('type', 'urn:problem-type:search-unavailable');

        // Indexing runs after the change committed, from the outbox: the
        // product is created even though its document could not be written.
        $id = $this->product('Created anyway', [['sku' => 'DOWN-1']]);
        $this->getJson('/api/v1/products/'.$id)->assertOk();
    }

    #[Test]
    public function a_rebuild_rewrites_every_document_and_removes_those_of_entities_that_are_gone(): void
    {
        $id = $this->product('Rebuilt mug', [['sku' => 'RB-1']]);
        $other = Tenant::factory()->create();

        // A stray document, as if written before a restore, and another tenant's.
        $this->engine->upsert('products', [
            ['id' => '0195d5a8-0000-7000-8000-000000000001', 'tenant_id' => $this->tenant->id, 'name' => 'Ghost mug', 'indexed_at' => 1],
            ['id' => '0195d5a8-0000-7000-8000-000000000002', 'tenant_id' => $other->id, 'name' => 'Not mine', 'indexed_at' => 1],
        ]);

        $this->runArtisan('search:rebuild', ['--tenant' => [$this->tenant->id], '--index' => ['products']])
            ->expectsOutputToContain('1 documents')
            ->assertSuccessful();

        self::assertSame(
            [$id, '0195d5a8-0000-7000-8000-000000000002'],
            array_column($this->engine->documents('products'), 'id'),
        );

        $this->runArtisan('search:rebuild', ['--index' => ['unknown']])->assertFailed();
    }
}
