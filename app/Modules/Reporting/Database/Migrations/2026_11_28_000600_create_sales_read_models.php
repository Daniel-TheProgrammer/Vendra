<?php

declare(strict_types=1);

use App\Shared\Tenancy\Rls\TenantRls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Sales per UTC day and currency, derived from the ledger (the source
        // of truth). Rewritten whole for a day, never edited row by row.
        Schema::create('daily_sales', function (Blueprint $table): void {
            $table->tenantId();
            $table->date('date');
            $table->char('currency', 3);
            // Orders whose sale was booked that day (free orders book nothing).
            $table->unsignedInteger('orders_count');
            // Sales Revenue credited that day (order subtotals, before tax).
            $table->bigInteger('gross_minor');
            // Sales Revenue reversed that day by cancellations.
            $table->bigInteger('cancelled_minor');
            // Refunds (contra-revenue) booked that day, before tax.
            $table->bigInteger('refunds_minor');
            // gross - cancelled - refunds.
            $table->bigInteger('net_minor');
            $table->timestampTz('refreshed_at', 6);

            $table->primary(['tenant_id', 'date', 'currency']);
        });

        DB::statement('ALTER TABLE daily_sales ADD CONSTRAINT daily_sales_net_check CHECK (net_minor = gross_minor - cancelled_minor - refunds_minor)');

        // Units and line revenue per variant, by the UTC day the order was
        // placed, for orders not cancelled.
        Schema::create('product_sales_daily', function (Blueprint $table): void {
            $table->tenantId();
            $table->date('date');
            $table->char('currency', 3);
            $table->uuid('variant_id');
            $table->string('sku', 64);
            $table->string('name', 401);
            $table->unsignedInteger('orders_count');
            $table->unsignedInteger('units');
            $table->bigInteger('revenue_minor');
            $table->timestampTz('refreshed_at', 6);

            $table->primary(['tenant_id', 'date', 'currency', 'variant_id']);
        });

        TenantRls::enable('daily_sales');
        TenantRls::enable('product_sales_daily');
    }

    public function down(): void
    {
        Schema::dropIfExists('product_sales_daily');
        Schema::dropIfExists('daily_sales');
    }
};
