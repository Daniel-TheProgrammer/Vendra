<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('api_keys', function (Blueprint $table): void {
            // Null: the key may use its default share of the tenant's plan.
            $table->integer('requests_per_minute')->nullable();
        });

        DB::statement('ALTER TABLE api_keys ADD CONSTRAINT api_keys_requests_per_minute_check CHECK (requests_per_minute IS NULL OR requests_per_minute > 0)');
    }

    public function down(): void
    {
        Schema::table('api_keys', function (Blueprint $table): void {
            $table->dropColumn('requests_per_minute');
        });
    }
};
