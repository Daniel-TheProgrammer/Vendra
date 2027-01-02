<?php

declare(strict_types=1);

namespace Tests\Feature\Http;

use App\Modules\Tenancy\Domain\TenantPlan;
use App\Modules\Tenancy\Infrastructure\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * ADR 0013: v2 inherits every v1 route and changes only what it redeclares;
 * a deprecated v1 route says so until its sunset, then is gone.
 */
final class ApiVersioningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeClock(CarbonImmutable::parse('2026-12-01 12:00:00', 'UTC'));
        $this->actingAsMember(Tenant::factory()->onPlan(TenantPlan::Pro)->create(['slug' => 'acme']));
    }

    #[Test]
    public function v2_overrides_the_tenant_with_a_new_shape_and_v1_is_unchanged(): void
    {
        $this->getJson('/api/v2/tenant')
            ->assertOk()
            ->assertExactJsonStructure(['data' => ['id', 'name', 'slug', 'plan' => ['code', 'rate_limit' => ['requests_per_minute', 'burst']], 'status', 'created_at', 'updated_at']])
            ->assertJsonPath('data.plan', ['code' => 'pro', 'rate_limit' => ['requests_per_minute' => 600, 'burst' => 600]])
            ->assertHeaderMissing('Deprecation')
            ->assertHeaderMissing('Sunset');

        $this->getJson('/api/v1/tenant')
            ->assertOk()
            ->assertExactJsonStructure(['data' => ['id', 'name', 'slug', 'plan', 'status', 'created_at', 'updated_at']])
            ->assertJsonPath('data.plan', 'pro')
            ->assertJsonPath('data.slug', 'acme');
    }

    #[Test]
    public function the_deprecated_v1_route_announces_its_sunset_and_successor(): void
    {
        $this->getJson('/api/v1/tenant')
            ->assertOk()
            ->assertHeader('Deprecation', '@'.CarbonImmutable::parse('2026-11-28', 'UTC')->getTimestamp())
            ->assertHeader('Sunset', 'Mon, 31 May 2027 00:00:00 GMT')
            ->assertHeader('Link', '<'.url('/api/v2/tenant').'>; rel="successor-version"');

        // Only that route: the rest of v1 is fully supported.
        $this->getJson('/api/v1/products')->assertOk()->assertHeaderMissing('Deprecation');
    }

    #[Test]
    public function after_its_sunset_a_retired_route_is_gone_and_names_its_successor(): void
    {
        $this->freezeClock(CarbonImmutable::parse('2027-05-31 00:00:00', 'UTC'));

        $this->getJson('/api/v1/tenant')
            ->assertStatus(410)
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertJsonPath('type', 'urn:problem-type:gone')
            ->assertJsonPath('detail', 'This endpoint was retired on 2027-05-31. Use '.url('/api/v2/tenant').' instead.');

        $this->getJson('/api/v2/tenant')->assertOk();
    }

    #[Test]
    public function v2_inherits_every_other_route_and_links_within_its_own_version(): void
    {
        $v2 = $this->postJson('/api/v2/products', ['name' => 'Kettle', 'variants' => [['sku' => 'KET-1']]])->assertCreated();
        $id = $v2->json('data.id');
        self::assertIsString($id);
        $v2->assertHeader('Location', url('/api/v2/products/'.$id));

        $this->getJson('/api/v2/products/'.$id)->assertOk()->assertJsonPath('data.name', 'Kettle');
        $this->getJson('/api/v1/products/'.$id)->assertOk()->assertJsonPath('data.name', 'Kettle');

        $this->postJson('/api/v1/products', ['name' => 'Teapot', 'variants' => [['sku' => 'TEA-1']]])
            ->assertCreated()
            ->assertHeader('Location', url('/api/v1/products/'.$this->latestProductId()));
    }

    #[Test]
    public function an_unknown_version_is_not_found(): void
    {
        $this->getJson('/api/v3/tenant')->assertNotFound()->assertJsonPath('type', 'urn:problem-type:not-found');
    }

    private function latestProductId(): string
    {
        $id = $this->getJson('/api/v1/products?per_page=1')->json('data.0.id');
        self::assertIsString($id);

        return $id;
    }
}
