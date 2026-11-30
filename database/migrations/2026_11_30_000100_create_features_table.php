<?php

declare(strict_types=1);

use App\Shared\Tenancy\Rls\TenantRls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Laravel Pennant's table. "scope" is "tenant:<id>" (TenantFeatures).
        Schema::create('features', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('scope');
            $table->text('value');
            $table->timestamps();

            $table->unique(['name', 'scope']);
        });

        TenantRls::markPlatformTable('features', 'flags are read while a request is still being routed and set by operators for any tenant; the scope column names the tenant and TenantFeatures is the only reader');
    }

    public function down(): void
    {
        Schema::dropIfExists('features');
    }
};
