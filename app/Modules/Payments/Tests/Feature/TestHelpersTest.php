<?php

declare(strict_types=1);

namespace App\Modules\Payments\Tests\Feature;

use App\Modules\Catalog\Application\Actions\AdjustStock;
use App\Modules\Catalog\Application\Commands\AdjustStockCommand;
use App\Modules\Catalog\Domain\AdjustmentReason;
use App\Modules\Catalog\Infrastructure\Models\Product;
use App\Modules\Catalog\Infrastructure\Models\ProductVariant;
use App\Modules\Identity\Domain\MembershipRole;
use App\Modules\Payments\Application\Services\PaymentAccounts;
use App\Modules\Tenancy\Infrastructure\Models\Tenant;
use App\Shared\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The customer's side of a fake payment, over HTTP, for smoke tests against
 * a deployed environment. Present only where it is switched on, with the
 * fake gateway, outside production.
 */
#[Group('database')]
final class TestHelpersTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        config(['payments.test_helpers' => true, 'payments.gateway' => 'fake']);

        $this->tenant = Tenant::factory()->create();
        $this->app->make(TenantContext::class)->runAs($this->tenant->id, function (): void {
            $variant = ProductVariant::query()->where('product_id', Product::factory()->withVariant('MUG-1', 2500)->create()->id)->valueOrFail('id');
            $this->app->make(AdjustStock::class)(new AdjustStockCommand($variant, 10, AdjustmentReason::Received));
            $this->app->make(PaymentAccounts::class)->connect('acct_1SmokeMerchant');
        });

        $this->actingAsMember($this->tenant, MembershipRole::Admin);
    }

    private function intent(): string
    {
        $variant = $this->app->make(TenantContext::class)->runAs(
            $this->tenant->id,
            static fn (): string => ProductVariant::query()->valueOrFail('id'),
        );
        $order = $this->postJson('/api/v1/orders', [
            'currency' => 'USD',
            'customer' => ['email' => 'buyer@example.com'],
            'lines' => [['variant_id' => $variant, 'quantity' => 1]],
        ])->assertCreated()->json('data.id');

        return (string) $this->postJson('/api/v1/orders/'.$order.'/payment-intents')->assertCreated()->json('data.id');
    }

    #[Test]
    public function an_authorised_intent_is_captured_through_the_api(): void
    {
        $intent = $this->intent();

        // Not confirmed by the customer yet: nothing to capture.
        $this->postJson('/api/v1/payment-intents/'.$intent.'/capture')->assertConflict();

        $this->postJson('/test-helpers/payment-intents/'.$intent.'/authorise')->assertNoContent();

        $this->postJson('/api/v1/payment-intents/'.$intent.'/capture')
            ->assertOk()
            ->assertJsonPath('data.status', 'succeeded');
    }

    #[Test]
    public function it_does_not_exist_unless_switched_on(): void
    {
        $intent = $this->intent();
        config(['payments.test_helpers' => false]);

        $this->postJson('/test-helpers/payment-intents/'.$intent.'/authorise')->assertNotFound();
    }

    #[Test]
    public function it_does_not_exist_with_a_real_gateway(): void
    {
        $intent = $this->intent();
        config(['payments.gateway' => 'stripe']);

        $this->postJson('/test-helpers/payment-intents/'.$intent.'/authorise')->assertNotFound();
    }

    #[Test]
    public function it_never_exists_in_production(): void
    {
        $intent = $this->intent();
        $this->app->detectEnvironment(static fn (): string => 'production');

        $this->postJson('/test-helpers/payment-intents/'.$intent.'/authorise')->assertNotFound();
    }

    #[Test]
    public function it_needs_the_permission_to_take_payments(): void
    {
        $intent = $this->intent();
        $this->actingAsMember($this->tenant, MembershipRole::ReadOnly);

        $this->postJson('/test-helpers/payment-intents/'.$intent.'/authorise')->assertForbidden();
    }
}
