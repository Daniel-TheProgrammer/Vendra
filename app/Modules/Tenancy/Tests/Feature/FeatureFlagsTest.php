<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Tests\Feature;

use App\Modules\Identity\Domain\MembershipRole;
use App\Modules\Reporting\Application\Cache\ReportCache;
use App\Modules\Tenancy\Infrastructure\Models\Tenant;
use App\Shared\Infrastructure\Features\Feature;
use App\Shared\Infrastructure\Features\TenantFeatures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Feature flags are decided per tenant: what GET /me/features reports is
 * what the API does for that tenant, and for no other.
 */
#[Group('database')]
final class FeatureFlagsTest extends TestCase
{
    use RefreshDatabase;

    private function features(): TenantFeatures
    {
        return $this->app->make(TenantFeatures::class);
    }

    #[Test]
    public function a_member_sees_every_flag_of_their_tenant(): void
    {
        $this->actingAsMember(role: MembershipRole::ReadOnly);

        $this->getJson('/api/v1/me/features')
            ->assertOk()
            ->assertExactJson(['data' => ['api_v2' => true, 'reporting_cache' => true]]);
    }

    #[Test]
    public function the_flags_need_authentication(): void
    {
        $this->getJson('/api/v1/me/features')->assertUnauthorized();
    }

    #[Test]
    public function a_flag_is_changed_for_one_tenant_only(): void
    {
        $acme = Tenant::factory()->create(['slug' => 'acme']);
        $globex = Tenant::factory()->create(['slug' => 'globex']);

        $this->runArtisan('tenant:feature', ['tenant' => 'acme', 'feature' => 'api_v2', 'state' => 'off'])->assertSuccessful();

        $this->actingAsMember($acme);
        $this->getJson('/api/v1/me/features')->assertOk()->assertJsonPath('data.api_v2', false)->assertJsonPath('data.reporting_cache', true);

        $this->actingAsMember($globex);
        $this->getJson('/api/v1/me/features')->assertOk()->assertJsonPath('data.api_v2', true);
    }

    #[Test]
    public function without_the_flag_v2_does_not_exist_for_the_tenant(): void
    {
        $tenant = Tenant::factory()->create();
        $this->actingAsMember($tenant);
        $this->getJson('/api/v2/tenant')->assertOk();

        $this->features()->set($tenant->id, Feature::ApiV2, false);

        $this->getJson('/api/v2/tenant')
            ->assertNotFound()
            ->assertJsonPath('detail', 'This API version is not enabled for your tenant.');
        $this->getJson('/api/v1/tenant')->assertOk();

        $this->actingAsMember();
        $this->getJson('/api/v2/tenant')->assertOk();
    }

    #[Test]
    public function a_tenant_keeps_its_value_when_the_default_changes_until_it_is_reset(): void
    {
        $early = Tenant::factory()->create();
        self::assertTrue($this->features()->active($early->id, Feature::ApiV2));

        config(['pennant.defaults.api_v2' => false]);
        $late = Tenant::factory()->create();

        self::assertTrue($this->features()->active($early->id, Feature::ApiV2));
        self::assertFalse($this->features()->active($late->id, Feature::ApiV2));

        $this->runArtisan('tenant:feature', ['tenant' => $early->id, 'feature' => 'api_v2', 'state' => 'default'])->assertSuccessful();
        self::assertFalse($this->features()->active($early->id, Feature::ApiV2));
    }

    #[Test]
    public function without_the_reporting_cache_flag_every_report_is_computed(): void
    {
        $tenant = Tenant::factory()->create();
        $cache = $this->app->make(ReportCache::class);
        $computed = 0;
        $report = static function () use (&$computed): int {
            return ++$computed;
        };

        self::assertSame([1, 1], [$cache->remember($tenant->id, 'sales', [], $report), $cache->remember($tenant->id, 'sales', [], $report)]);

        $this->features()->set($tenant->id, Feature::ReportingCache, false);

        self::assertSame([2, 3], [$cache->remember($tenant->id, 'sales', [], $report), $cache->remember($tenant->id, 'sales', [], $report)]);
    }

    #[Test]
    public function the_command_refuses_what_it_does_not_know(): void
    {
        Tenant::factory()->create(['slug' => 'acme']);

        $this->runArtisan('tenant:feature', ['tenant' => 'nobody'])->assertFailed();
        $this->runArtisan('tenant:feature', ['tenant' => 'acme', 'feature' => 'teleport', 'state' => 'on'])->assertFailed();
        $this->runArtisan('tenant:feature', ['tenant' => 'acme', 'feature' => 'api_v2', 'state' => 'maybe'])->assertFailed();
        $this->runArtisan('tenant:feature', ['tenant' => 'acme'])->assertSuccessful();
    }
}
