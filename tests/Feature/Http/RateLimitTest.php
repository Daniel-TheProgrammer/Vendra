<?php

declare(strict_types=1);

namespace Tests\Feature\Http;

use App\Modules\Identity\Application\Services\ApiKeyIssuer;
use App\Modules\Identity\Domain\ApiScope;
use App\Modules\Identity\Domain\MembershipRole;
use App\Modules\Tenancy\Domain\TenantPlan;
use App\Modules\Tenancy\Infrastructure\Models\Tenant;
use App\Shared\Application\Clock\FrozenClock;
use App\Shared\Infrastructure\RateLimiting\RateLimiterUnavailable;
use App\Shared\Infrastructure\RateLimiting\TokenBuckets;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

final class RateLimitTest extends TestCase
{
    use RefreshDatabase;

    private FrozenClock $clock;

    protected function setUp(): void
    {
        parent::setUp();

        // Buckets refill with time; frozen, a minute's allowance is exactly that.
        $this->clock = $this->freezeClock();
    }

    #[Test]
    public function the_61st_request_in_a_minute_on_the_free_plan_is_refused_and_a_pro_tenant_is_unaffected(): void
    {
        $free = Tenant::factory()->onPlan(TenantPlan::Free)->create();
        $this->actingAsMember($free);

        for ($i = 1; $i <= 60; $i++) {
            $this->getJson('/api/v1/tenant')
                ->assertOk()
                ->assertHeader('RateLimit-Limit', '60')
                ->assertHeader('RateLimit-Remaining', (string) (60 - $i));
        }

        $refused = $this->getJson('/api/v1/tenant');

        $refused->assertStatus(429)
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertHeader('RateLimit-Limit', '60')
            ->assertHeader('RateLimit-Remaining', '0')
            ->assertHeader('RateLimit-Reset', '60')
            ->assertHeader('Retry-After', '1')
            ->assertJson([
                'type' => 'urn:problem-type:rate-limited',
                'status' => 429,
                'limit_scope' => 'tenant',
            ]);
        self::assertNotNull($refused->json('request_id'));

        $pro = Tenant::factory()->onPlan(TenantPlan::Pro)->create();
        $this->actingAsMember($pro);

        $this->getJson('/api/v1/tenant')
            ->assertOk()
            ->assertHeader('RateLimit-Limit', '600')
            ->assertHeader('RateLimit-Remaining', '599');
    }

    #[Test]
    public function the_bucket_refills_at_the_plan_rate(): void
    {
        $this->actingAsMember(Tenant::factory()->create());
        $this->spend(60, '/api/v1/tenant');
        $this->getJson('/api/v1/tenant')->assertStatus(429);

        $this->clock->advance('1 second');

        $this->getJson('/api/v1/tenant')->assertOk()->assertHeader('RateLimit-Remaining', '0');
        $this->getJson('/api/v1/tenant')->assertStatus(429);

        $this->clock->advance('1 minute');

        $this->getJson('/api/v1/tenant')->assertOk()->assertHeader('RateLimit-Remaining', '59');
    }

    #[Test]
    public function every_member_of_a_tenant_draws_from_the_same_bucket(): void
    {
        $tenant = Tenant::factory()->create();

        $this->actingAsMember($tenant);
        $this->spend(40, '/api/v1/tenant');

        $this->actingAsMember($tenant, MembershipRole::ReadOnly);
        $this->getJson('/api/v1/tenant')->assertOk()->assertHeader('RateLimit-Remaining', '19');
    }

    #[Test]
    public function an_api_key_gets_half_the_plan_by_default_and_a_refusal_costs_the_tenant_nothing(): void
    {
        $tenant = Tenant::factory()->create();
        $key = $this->app->make(ApiKeyIssuer::class)->issue($tenant->id, 'Sync', [ApiScope::TenantRead], null, null);

        for ($i = 1; $i <= 30; $i++) {
            $this->withToken($key->plainTextKey)->getJson('/api/v1/tenant')
                ->assertOk()
                ->assertHeader('RateLimit-Limit', '30')
                ->assertHeader('RateLimit-Remaining', (string) (30 - $i));
        }

        for ($i = 0; $i < 5; $i++) {
            $this->withToken($key->plainTextKey)->getJson('/api/v1/tenant')
                ->assertStatus(429)
                ->assertJson(['limit_scope' => 'api_key']);
        }

        // 30 taken by the key, none by its five refused attempts.
        $this->actingAsMember($tenant);
        $this->getJson('/api/v1/tenant')->assertOk()->assertHeader('RateLimit-Remaining', '29');
    }

    #[Test]
    public function an_api_key_can_have_a_limit_of_its_own_which_survives_rotation(): void
    {
        $tenant = Tenant::factory()->create();
        $this->actingAsMember($tenant);

        $created = $this->postJson('/api/v1/api-keys', [
            'name' => 'Nightly export',
            'scopes' => [ApiScope::TenantRead->value],
            'requests_per_minute' => 5,
        ])->assertCreated()->assertJsonPath('data.requests_per_minute', 5);

        $rotated = $this->postJson('/api/v1/api-keys/'.$created->json('data.id').'/rotate')
            ->assertCreated()
            ->assertJsonPath('data.requests_per_minute', 5);

        $secret = $rotated->json('data.key');
        self::assertIsString($secret);
        $this->forgetAuthenticatedUser();

        $this->spend(5, '/api/v1/tenant', $secret);
        $this->withToken($secret)->getJson('/api/v1/tenant')
            ->assertStatus(429)
            ->assertHeader('RateLimit-Limit', '5')
            ->assertHeader('Retry-After', '12');
    }

    #[Test]
    public function an_api_key_limit_above_the_plan_is_capped_by_the_plan(): void
    {
        $tenant = Tenant::factory()->create();
        $issuer = $this->app->make(ApiKeyIssuer::class);
        $key = $issuer->issue($tenant->id, 'Greedy', [ApiScope::TenantRead], null, null, requestsPerMinute: 5000);

        $this->withToken($key->plainTextKey)->getJson('/api/v1/tenant')
            ->assertOk()
            ->assertHeader('RateLimit-Limit', '60');
    }

    #[Test]
    public function anonymous_requests_are_limited_per_ip(): void
    {
        config(['rate_limits.anonymous' => ['per_minute' => 60, 'burst' => 3]]);

        $this->postJson('/api/v1/auth/password/forgot', ['email' => 'nobody@example.com'])
            ->assertHeader('RateLimit-Limit', '3')
            ->assertHeader('RateLimit-Remaining', '2');
        $this->getJson('/api/v1/tenant')->assertUnauthorized();
        $this->getJson('/api/v1/tenant')->assertUnauthorized();

        $this->getJson('/api/v1/tenant')
            ->assertStatus(429)
            ->assertHeader('Retry-After', '1')
            ->assertJson(['limit_scope' => 'ip']);

        $this->getJson('/api/v1/tenant', ['REMOTE_ADDR' => '203.0.113.9'])->assertUnauthorized();
    }

    #[Test]
    public function rejected_credentials_cost_the_ip_and_valid_ones_do_not(): void
    {
        config(['rate_limits.anonymous' => ['per_minute' => 60, 'burst' => 2]]);
        $tenant = Tenant::factory()->create();
        $key = $this->app->make(ApiKeyIssuer::class)->issue($tenant->id, 'Sync', [ApiScope::TenantRead], null, null);

        $this->spend(5, '/api/v1/tenant', $key->plainTextKey);

        $wrong = 'vendra_sk_abcdefgh_'.str_repeat('x', 40);
        $this->forgetAuthenticatedUser();
        $this->withToken($wrong)->getJson('/api/v1/tenant')->assertUnauthorized();
        $this->withToken($wrong)->getJson('/api/v1/tenant')->assertUnauthorized();
        $this->withToken($wrong)->getJson('/api/v1/tenant')->assertStatus(429)->assertJson(['limit_scope' => 'ip']);

        // Authenticated traffic from the same address goes on.
        $this->forgetAuthenticatedUser();
        $this->withToken($key->plainTextKey)->getJson('/api/v1/tenant')->assertOk();
    }

    #[Test]
    public function stripe_webhooks_are_not_subject_to_the_anonymous_limit(): void
    {
        config(['rate_limits.anonymous' => ['per_minute' => 60, 'burst' => 1]]);

        for ($i = 0; $i < 3; $i++) {
            $response = $this->postJson('/api/v1/webhooks/stripe', []);
            self::assertNotSame(429, $response->getStatusCode());
            $response->assertHeaderMissing('RateLimit-Limit');
        }
    }

    #[Test]
    public function requests_go_through_when_the_limiter_store_is_down(): void
    {
        Exceptions::fake();
        // Nothing listens on port 1.
        config([
            'database.redis.unreachable' => ['host' => '127.0.0.1', 'port' => 1, 'database' => 0, 'max_retries' => 0, 'timeout' => 0.5],
            'rate_limits.redis_connection' => 'unreachable',
        ]);
        $this->app->forgetInstance(TokenBuckets::class);
        $this->actingAsMember(Tenant::factory()->create());

        $this->getJson('/api/v1/tenant')->assertOk()->assertHeaderMissing('RateLimit-Limit');
        $this->forgetAuthenticatedUser();
        $this->withToken('vendra_sk_abcdefgh_'.str_repeat('x', 40))->getJson('/api/v1/tenant')->assertUnauthorized();
        $this->withoutToken()->getJson('/api/v1/tenant')->assertUnauthorized();

        Exceptions::assertReported(RateLimiterUnavailable::class);
    }

    #[Test]
    public function rate_limits_can_be_switched_off(): void
    {
        config(['rate_limits.enabled' => false]);
        $this->actingAsMember(Tenant::factory()->create());

        $this->spend(61, '/api/v1/tenant');
        $this->getJson('/api/v1/tenant')->assertOk()->assertHeaderMissing('RateLimit-Limit');
    }

    private function spend(int $requests, string $uri, ?string $token = null): void
    {
        for ($i = 0; $i < $requests; $i++) {
            $request = $token === null ? $this : $this->withToken($token);
            $this->assertSucceeded($request->getJson($uri));
        }
    }

    /**
     * @param  TestResponse<Response>  $response
     */
    private function assertSucceeded(TestResponse $response): void
    {
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    }
}
