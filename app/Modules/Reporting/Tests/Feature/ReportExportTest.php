<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Tests\Feature;

use App\Modules\Catalog\Application\Actions\AdjustStock;
use App\Modules\Catalog\Application\Commands\AdjustStockCommand;
use App\Modules\Catalog\Domain\AdjustmentReason;
use App\Modules\Catalog\Infrastructure\Models\Product;
use App\Modules\Catalog\Infrastructure\Models\ProductVariant;
use App\Modules\Identity\Domain\ApiScope;
use App\Modules\Reporting\Application\Exports\ExportFiles;
use App\Modules\Reporting\Infrastructure\Jobs\BuildReportExport;
use App\Modules\Reporting\Infrastructure\Notifications\ExportReady;
use App\Modules\Tenancy\Infrastructure\Models\Tenant;
use App\Shared\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Support\IssuesApiKeys;
use Tests\TestCase;

#[Group('database')]
final class ReportExportTest extends TestCase
{
    use IssuesApiKeys;
    use RefreshDatabase;

    private Tenant $tenant;

    private FilesystemAdapter $disk;

    protected function setUp(): void
    {
        parent::setUp();

        config(['reports.exports.disk' => 's3', 'reports.exports.public_endpoint' => null]);
        $disk = Storage::fake('s3');
        self::assertInstanceOf(FilesystemAdapter::class, $disk);
        $this->disk = $disk;
        $this->disk->buildTemporaryUrlsUsing(fn (string $path, DateTimeInterface $expires): string => 'https://exports.test/'.$path.'?expires='.$expires->getTimestamp());
        Notification::fake();

        $this->freezeClock(CarbonImmutable::parse('2026-11-12T10:00:00Z'));
        $this->tenant = Tenant::factory()->create();
        $this->actingAsMember($this->tenant);
    }

    private function sell(string $sku, string $productName, int $quantity): void
    {
        $variant = $this->app->make(TenantContext::class)->runAs($this->tenant->id, function () use ($sku, $productName): string {
            $product = Product::factory()->withVariant($sku, 1000)->create(['name' => $productName]);
            $variant = ProductVariant::query()->where('product_id', $product->id)->valueOrFail('id');
            $this->app->make(AdjustStock::class)(new AdjustStockCommand($variant, 100, AdjustmentReason::Received));

            return $variant;
        });

        $this->postJson('/api/v1/orders', [
            'currency' => 'USD',
            'customer' => ['email' => 'buyer@example.com'],
            'lines' => [['variant_id' => $variant, 'quantity' => $quantity]],
        ])->assertCreated();
    }

    #[Test]
    public function an_export_is_built_in_the_background_stored_privately_and_mailed_to_whoever_asked(): void
    {
        $this->sell('TEA-1', 'Green tea', 3);
        $this->sell('CUP-1', '=HYPERLINK("http://evil.example","Cup")', 1);

        $requested = $this->postJson('/api/v1/reports/exports', ['report' => 'top_products', 'from' => '2026-11-01', 'to' => '2026-11-30', 'currency' => 'USD'])
            ->assertStatus(202)
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.download', null);
        $id = $requested->json('data.id');
        $requested->assertHeader('Location', route('api.v1.reports.exports.show', ['export' => $id]));

        $path = 'report-exports/'.$this->tenant->id.'/'.$id.'.csv';
        $this->disk->assertExists($path);

        $lines = explode("\n", trim((string) $this->disk->get($path)));
        self::assertSame('rank,variant_id,sku,name,currency,orders,units,revenue', $lines[0]);
        self::assertStringEndsWith(',TEA-1,"Green tea",USD,1,3,30.00', $lines[1]);
        // A product name that a spreadsheet would run as a formula stays text.
        self::assertStringContainsString(',CUP-1,"\'=HYPERLINK(""http://evil.example"",""Cup"")",USD,1,1,10.00', $lines[2]);

        $shown = $this->getJson('/api/v1/reports/exports/'.$id);
        self::assertEqualsCanonicalizing(['currency' => 'USD', 'from' => '2026-11-01', 'to' => '2026-11-30'], $shown->json('data.parameters'));
        $shown
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.status', 'ready')
            ->assertJsonPath('data.row_count', 2)
            ->assertJsonPath('data.file_expires_at', '2026-11-19T10:00:00Z')
            // A short-lived link, signed afresh on every read.
            ->assertJsonPath('data.download.expires_at', '2026-11-12T10:15:00Z')
            ->assertJsonPath('data.download.url', 'https://exports.test/'.$path.'?expires='.CarbonImmutable::parse('2026-11-12T10:15:00Z')->getTimestamp());

        Notification::assertSentOnDemand(ExportReady::class, fn (ExportReady $notification, array $channels, AnonymousNotifiable $notifiable): bool => $notifiable->routes['mail'] === $this->tenantOwnerEmail()
            && $notification->exportId === $id
            && $notification->url === 'https://exports.test/'.$path.'?expires='.CarbonImmutable::parse('2026-11-13T10:00:00Z')->getTimestamp());
    }

    private function tenantOwnerEmail(): string
    {
        $email = DB::table('users')->join('memberships', 'memberships.user_id', '=', 'users.id')->where('memberships.tenant_id', $this->tenant->id)->value('users.email');
        self::assertIsString($email);

        return $email;
    }

    #[Test]
    public function an_api_key_polls_for_its_export_and_nobody_is_mailed(): void
    {
        $this->sell('TEA-1', 'Green tea', 2);
        $this->actingAsApiKey($this->tenant, [ApiScope::ReportsRead]);

        $id = $this->postJson('/api/v1/reports/exports', ['report' => 'sales', 'from' => '2026-11-01', 'to' => '2026-11-30', 'group_by' => 'week'])
            ->assertStatus(202)
            ->json('data.id');

        $this->getJson('/api/v1/reports/exports/'.$id)->assertJsonPath('data.status', 'ready')->assertJsonPath('data.row_count', 1);
        self::assertSame(
            "period_start,currency,orders,gross,cancelled,refunds,net\n2026-11-09,USD,1,20.00,0.00,0.00,20.00\n",
            $this->disk->get('report-exports/'.$this->tenant->id.'/'.$id.'.csv'),
        );
        Notification::assertNothingSent();
    }

    #[Test]
    public function exports_belong_to_their_tenant_and_expire(): void
    {
        $id = $this->postJson('/api/v1/reports/exports', ['report' => 'product_sales', 'from' => '2026-11-01', 'to' => '2026-11-30'])->assertStatus(202)->json('data.id');
        $path = 'report-exports/'.$this->tenant->id.'/'.$id.'.csv';
        $this->disk->assertExists($path);

        $this->actingAsMember(Tenant::factory()->create());
        $this->getJson('/api/v1/reports/exports/'.$id)->assertNotFound();

        $this->actingAsMember($this->tenant);
        $this->freezeClock(CarbonImmutable::parse('2026-11-19T10:00:01Z'));
        $this->runArtisan('reports:prune-exports')->expectsOutputToContain('Pruned 1 export(s).')->assertSuccessful();

        $this->disk->assertMissing($path);
        $this->getJson('/api/v1/reports/exports/'.$id)
            ->assertOk()
            ->assertJsonPath('data.status', 'expired')
            ->assertJsonPath('data.download', null)
            ->assertJsonPath('data.file_expires_at', null);
    }

    #[Test]
    public function a_failed_export_says_so_instead_of_staying_pending(): void
    {
        Queue::fake();
        $id = $this->postJson('/api/v1/reports/exports', ['report' => 'sales', 'from' => '2026-11-01', 'to' => '2026-11-30'])->assertStatus(202)->json('data.id');

        /** @var BuildReportExport|null $job */
        $job = null;
        Queue::assertPushed(BuildReportExport::class, static function (BuildReportExport $pushed) use ($id, &$job): bool {
            $job = $pushed;

            return $pushed->exportId === $id;
        });
        self::assertInstanceOf(BuildReportExport::class, $job);

        // The storage refuses the file on every attempt; after the last one
        // the worker calls failed().
        $this->app->instance(ExportFiles::class, new ExportFiles(new class implements Factory
        {
            public function disk($name = null): Filesystem
            {
                throw new RuntimeException('Bucket unreachable.');
            }
        }, config()));

        try {
            $this->app->call($job->handle(...));
            self::fail('The export cannot be stored.');
        } catch (RuntimeException $e) {
            $job->failed($e);
        }

        $this->getJson('/api/v1/reports/exports/'.$id)
            ->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.download', null)
            ->assertJsonPath('data.error', 'The export could not be built: RuntimeException. Request it again.');
    }

    #[Test]
    public function export_requests_are_validated(): void
    {
        $this->postJson('/api/v1/reports/exports', ['report' => 'everything', 'from' => '2026-11-01', 'to' => '2026-11-30'])->assertUnprocessable()->assertJsonValidationErrors('report');
        $this->postJson('/api/v1/reports/exports', ['report' => 'top_products', 'from' => '2026-11-01', 'to' => '2026-11-30'])->assertUnprocessable()->assertJsonValidationErrors('currency');
        $this->postJson('/api/v1/reports/exports', ['report' => 'sales', 'from' => '2026-11-30', 'to' => '2026-11-01'])->assertUnprocessable();
        $this->postJson('/api/v1/reports/exports', ['report' => 'sales', 'from' => '2019-01-01', 'to' => '2026-11-30'])->assertUnprocessable()->assertJsonPath('type', 'urn:problem-type:invalid-report-period');
    }
}
