<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // 2026_11_23_000006 replaced the (variant_id, currency) unique index
        // with two partial ones, neither usable for a plain "variant_id = ?".
        // Every price lookup by variant (eager loading a product's prices,
        // the foreign key's cascade when a variant goes) then scanned the
        // whole table: 10 ms per variant at 100,000 prices.
        DB::statement('CREATE INDEX variant_prices_tenant_variant_index ON variant_prices (tenant_id, variant_id)');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS variant_prices_tenant_variant_index');
    }
};
