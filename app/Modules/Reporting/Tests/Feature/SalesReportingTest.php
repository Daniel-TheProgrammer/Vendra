<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Tests\Feature;

use App\Modules\Catalog\Application\Actions\AdjustStock;
use App\Modules\Catalog\Application\Commands\AdjustStockCommand;
use App\Modules\Catalog\Domain\AdjustmentReason;
use App\Modules\Catalog\Infrastructure\Models\Product;
use App\Modules\Catalog\Infrastructure\Models\ProductVariant;
use App\Modules\Identity\Domain\ApiScope;
use App\Modules\Identity\Domain\MembershipRole;
use App\Modules\Ledger\Domain\ChartOfAccounts;
use App\Modules\Orders\Domain\Pricing\TaxStrategy;
use App\Modules\Payments\Application\Gateway\GatewayAccount;
use App\Modules\Payments\Application\Services\PaymentAccounts;
use App\Modules\Payments\Infrastructure\Gateway\FakeGateway;
use App\Modules\Payments\Infrastructure\Models\PaymentIntent;
use App\Modules\Tenancy\Infrastructure\Models\Tenant;
use App\Shared\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\IssuesApiKeys;
use Tests\TestCase;

/**
 * The sales read models against their source of truth, the ledger, and the
 * report endpoints and cache in front of them.
 */
#[Group('database')]
final class SalesReportingTest extends TestCase
{
    use IssuesApiKeys;
    use RefreshDatabase;

    private const ACCOUNT = 'acct_1ReportsMerchant';

    private Tenant $tenant;

    private TenantContext $context;

    private string $kettle;

    private string $mug;

    protected function setUp(): void
    {
        parent::setUp();

        config(['orders.tax_rate_basis_points' => 1000]);
        $this->app->forgetInstance(TaxStrategy::class);

        $this->tenant = Tenant::factory()->create();
        $this->context = $this->app->make(TenantContext::class);
        [$this->kettle, $this->mug] = $this->asTenant(function (): array {
            $variants = [];

            foreach (['KETTLE-1' => 2500, 'MUG-1' => 800] as $sku => $price) {
                $variant = ProductVariant::query()->where('product_id', Product::factory()->withVariant($sku, $price)->create()->id)->valueOrFail('id');
                $this->app->make(AdjustStock::class)(new AdjustStockCommand($variant, 100, AdjustmentReason::Received));
                $variants[] = $variant;
            }

            $this->app->make(PaymentAccounts::class)->connect(self::ACCOUNT);

            return $variants;
        });

        $this->actingAsMember($this->tenant);
    }

    /**
     * @template T
     *
     * @param  callable(): T  $operation
     * @return T
     */
    private function asTenant(callable $operation): mixed
    {
        return $this->context->runAs($this->tenant->id, $operation);
    }

    private function at(string $instant): void
    {
        $this->freezeClock(CarbonImmutable::parse($instant));
    }

    /**
     * @param  array<string, int>  $quantities  variant id => quantity
     */
    private function order(array $quantities): string
    {
        return $this->postJson('/api/v1/orders', [
            'currency' => 'USD',
            'customer' => ['email' => 'buyer@example.com'],
            'lines' => array_map(static fn (string $variant, int $quantity): array => ['variant_id' => $variant, 'quantity' => $quantity], array_keys($quantities), $quantities),
        ])->assertCreated()->json('data.id');
    }

    private function pay(string $order): string
    {
        $intent = $this->postJson('/api/v1/orders/'.$order.'/payment-intents')->assertCreated()->json('data.id');
        $ref = $this->asTenant(static fn (): string => PaymentIntent::query()->whereKey($intent)->valueOrFail('gateway_ref'));
        $this->app->make(FakeGateway::class)->authorise(new GatewayAccount(self::ACCOUNT), $ref);
        $this->postJson('/api/v1/payment-intents/'.$intent.'/capture')->assertOk();

        return $intent;
    }

    /**
     * Three days of trading:
     *   Nov 2: A (4 kettles, 100.00) placed and paid; B (2 mugs, 16.00) placed.
     *   Nov 3: C (1 kettle, 3 mugs, 49.00) placed; B cancelled.
     *   Nov 4: 25.00 of A refunded (22.73 of it revenue, the rest tax).
     *
     * @return array{a: string, b: string, c: string}
     */
    private function trade(): array
    {
        $this->at('2026-11-02T09:00:00Z');
        $a = $this->order([$this->kettle => 4]);
        $intent = $this->pay($a);
        $b = $this->order([$this->mug => 2]);

        $this->at('2026-11-03T15:30:00Z');
        $c = $this->order([$this->kettle => 1, $this->mug => 3]);
        $this->postJson('/api/v1/orders/'.$b.'/cancel')->assertOk();

        $this->at('2026-11-04T23:59:59Z');
        $this->postJson('/api/v1/payment-intents/'.$intent.'/refunds', ['amount' => '25.00'])->assertCreated();

        return ['a' => $a, 'b' => $b, 'c' => $c];
    }

    /**
     * Per UTC day, straight from the journal: how much Sales Revenue grew
     * (credits less debits) and how much was refunded.
     *
     * @return array<string, array{revenue: int, refunds: int}>
     */
    private function ledgerByDay(): array
    {
        $rows = $this->asTenant(static fn () => DB::select(<<<'SQL'
            SELECT to_char(e.posted_at AT TIME ZONE 'UTC', 'YYYY-MM-DD') AS day, a.code,
                   sum(l.credit - l.debit) AS net_credit
            FROM journal_lines l
            JOIN journal_entries e ON e.id = l.entry_id
            JOIN ledger_accounts a ON a.id = l.account_id
            WHERE a.code IN (?, ?)
            GROUP BY 1, 2
            SQL, [ChartOfAccounts::SALES_REVENUE, ChartOfAccounts::REFUNDS]));

        $days = [];

        foreach ($rows as $row) {
            $days[$row->day] ??= ['revenue' => 0, 'refunds' => 0];
            $days[$row->day][$row->code === ChartOfAccounts::SALES_REVENUE ? 'revenue' : 'refunds'] = $row->code === ChartOfAccounts::SALES_REVENUE ? (int) $row->net_credit : -(int) $row->net_credit;
        }

        ksort($days);

        return $days;
    }

    /**
     * @return array<string, array{revenue: int, refunds: int}>
     */
    private function readModelByDay(): array
    {
        $days = [];

        foreach ($this->asTenant(static fn () => DB::table('daily_sales')->orderBy('date')->get()) as $row) {
            $days[(string) $row->date] = ['revenue' => (int) $row->gross_minor - (int) $row->cancelled_minor, 'refunds' => (int) $row->refunds_minor];
        }

        return $days;
    }

    #[Test]
    public function daily_sales_for_each_day_equal_the_ledgers_sales_revenue_and_refunds_movement(): void
    {
        $this->trade();

        $ledger = $this->ledgerByDay();
        self::assertSame([
            '2026-11-02' => ['revenue' => 11600, 'refunds' => 0],
            '2026-11-03' => ['revenue' => 4900 - 1600, 'refunds' => 0],
            '2026-11-04' => ['revenue' => 0, 'refunds' => 2273],
        ], $ledger);
        self::assertSame($ledger, $this->readModelByDay());

        $this->asTenant(function (): void {
            $row = DB::table('daily_sales')->where('date', '2026-11-03')->sole();
            self::assertSame([1, 4900, 1600, 0, 3300], [(int) $row->orders_count, (int) $row->gross_minor, (int) $row->cancelled_minor, (int) $row->refunds_minor, (int) $row->net_minor]);
        });

        // Rebuilt from scratch, the read model comes out identical.
        $this->asTenant(static fn () => DB::table('daily_sales')->update(['gross_minor' => 1, 'net_minor' => DB::raw('1 - cancelled_minor - refunds_minor')]));
        $this->at('2026-11-05T03:00:00Z');
        $this->runArtisan('reports:rebuild', ['--from' => '2026-11-01'])->assertSuccessful();
        self::assertSame($ledger, $this->readModelByDay());
    }

    #[Test]
    public function sales_are_reported_per_day_week_and_month(): void
    {
        $this->trade();

        $this->getJson('/api/v1/reports/sales?from=2026-11-01&to=2026-11-30')
            ->assertOk()
            ->assertJsonPath('meta.group_by', 'day')
            ->assertJsonPath('data', [
                ['period' => '2026-11-02', 'currency' => 'USD', 'orders_count' => 2, 'gross' => '116.00', 'cancelled' => '0.00', 'refunds' => '0.00', 'net' => '116.00'],
                ['period' => '2026-11-03', 'currency' => 'USD', 'orders_count' => 1, 'gross' => '49.00', 'cancelled' => '16.00', 'refunds' => '0.00', 'net' => '33.00'],
                ['period' => '2026-11-04', 'currency' => 'USD', 'orders_count' => 0, 'gross' => '0.00', 'cancelled' => '0.00', 'refunds' => '22.73', 'net' => '-22.73'],
            ]);

        // ISO weeks start on Monday: Nov 2 (a Monday) to Nov 8.
        $this->getJson('/api/v1/reports/sales?from=2026-11-01&to=2026-11-30&group_by=week')
            ->assertJsonPath('data.0', ['period' => '2026-11-02', 'currency' => 'USD', 'orders_count' => 3, 'gross' => '165.00', 'cancelled' => '16.00', 'refunds' => '22.73', 'net' => '126.27'])
            ->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/reports/sales?from=2026-11-01&to=2026-11-30&group_by=month')->assertJsonPath('data.0.period', '2026-11-01');

        $this->getJson('/api/v1/reports/sales?from=2026-11-03&to=2026-11-03')->assertJsonPath('data.*.period', ['2026-11-03']);
        $this->getJson('/api/v1/reports/sales?from=2026-11-01&to=2026-11-30&currency=EUR')->assertJsonPath('data', []);
    }

    #[Test]
    public function top_products_rank_variants_by_revenue_or_units_and_leave_out_cancelled_orders(): void
    {
        $this->trade();

        $this->getJson('/api/v1/reports/top-products?from=2026-11-01&to=2026-11-30&currency=USD')
            ->assertOk()
            ->assertJsonPath('data.*.variant_id', [$this->kettle, $this->mug])
            ->assertJsonPath('data.*.sku', ['KETTLE-1', 'MUG-1'])
            // B's two mugs were cancelled: only C's three count.
            ->assertJsonPath('data.*.orders_count', [2, 1])
            ->assertJsonPath('data.*.units', [5, 3])
            ->assertJsonPath('data.*.revenue', ['125.00', '24.00']);

        $this->getJson('/api/v1/reports/top-products?from=2026-11-01&to=2026-11-30&currency=USD&by=units&limit=1')
            ->assertJsonPath('data.*.sku', ['KETTLE-1']);
        $this->getJson('/api/v1/reports/top-products?from=2026-11-03&to=2026-11-03&currency=USD&by=units')
            ->assertJsonPath('data.*.sku', ['MUG-1', 'KETTLE-1']);
        $this->getJson('/api/v1/reports/top-products?from=2026-11-01&to=2026-11-30')->assertUnprocessable()->assertJsonValidationErrors('currency');
    }

    #[Test]
    public function the_ledger_summary_reads_the_ledger_for_the_period(): void
    {
        $this->trade();

        $this->getJson('/api/v1/reports/ledger-summary?from=2026-11-01&to=2026-11-30')
            ->assertOk()
            ->assertJsonPath('data', [[
                'currency' => 'USD',
                'revenue' => '149.00',
                'refunds' => '22.73',
                // 10 % of what is still owed: A (10.00) and C (4.90), less 2.27 refunded.
                'tax' => '12.63',
                // A captured (110.00 less a 3.49 fee), then 25.00 refunded.
                'fees' => '3.49',
                'cash' => '81.51',
                'receivable' => '53.90',
                'customer_credits' => '0.00',
                'net_revenue' => '126.27',
            ]]);

        $this->getJson('/api/v1/reports/ledger-summary?from=2026-11-04&to=2026-11-04')
            ->assertJsonPath('data.0.revenue', '0.00')
            ->assertJsonPath('data.0.refunds', '22.73');
    }

    #[Test]
    public function the_report_cache_is_invalidated_when_an_order_is_placed(): void
    {
        $this->at('2026-11-10T08:00:00Z');
        $this->order([$this->mug => 1]);

        $url = '/api/v1/reports/sales?from=2026-11-10&to=2026-11-10';
        $this->getJson($url)->assertJsonPath('data.0.orders_count', 1);

        // Within its five minutes, a cached report is not recomputed: a
        // change made behind the read model's back does not show.
        $this->asTenant(static fn () => DB::table('daily_sales')->update(['orders_count' => 41]));
        $this->getJson($url)->assertJsonPath('data.0.orders_count', 1);

        // An order is placed: its events refresh the read model, which
        // invalidates every cached report of the tenant.
        $this->order([$this->mug => 2]);
        $this->getJson($url)->assertJsonPath('data.0.orders_count', 2)->assertJsonPath('data.0.gross', '24.00');
    }

    #[Test]
    public function a_cached_report_is_never_served_to_another_tenant(): void
    {
        $this->at('2026-11-10T08:00:00Z');
        $this->order([$this->mug => 1]);
        $url = '/api/v1/reports/sales?from=2026-11-10&to=2026-11-10';
        $this->getJson($url)->assertJsonCount(1, 'data');

        $this->actingAsMember(Tenant::factory()->create());
        $this->getJson($url)->assertOk()->assertJsonPath('data', []);
        $this->getJson('/api/v1/reports/ledger-summary?from=2026-11-10&to=2026-11-10')->assertJsonPath('data', []);
    }

    #[Test]
    public function every_role_and_the_reports_scope_may_read_reports(): void
    {
        $url = '/api/v1/reports/sales?from=2026-11-01&to=2026-11-30';

        $this->actingAsMember($this->tenant, MembershipRole::ReadOnly);
        $this->getJson($url)->assertOk();

        $this->actingAsApiKey($this->tenant, [ApiScope::ReportsRead]);
        $this->getJson($url)->assertOk();

        $this->actingAsApiKey($this->tenant, [ApiScope::OrdersRead, ApiScope::LedgerRead]);
        $this->getJson($url)->assertForbidden();
    }

    #[Test]
    public function periods_are_whole_days_in_order_and_at_most_three_years(): void
    {
        $this->getJson('/api/v1/reports/sales')->assertUnprocessable()->assertJsonValidationErrors(['from', 'to']);
        $this->getJson('/api/v1/reports/sales?from=2026-11-01T00:00:00Z&to=2026-11-30')->assertUnprocessable()->assertJsonValidationErrors('from');
        $this->getJson('/api/v1/reports/sales?from=2026-11-30&to=2026-11-01')->assertUnprocessable()->assertJsonValidationErrors('to');
        $this->getJson('/api/v1/reports/sales?from=2020-01-01&to=2026-11-30')
            ->assertUnprocessable()
            ->assertJsonPath('type', 'urn:problem-type:invalid-report-period');
        $this->getJson('/api/v1/reports/sales?from=2026-11-01&to=2026-11-30&group_by=year')->assertUnprocessable();
    }
}
