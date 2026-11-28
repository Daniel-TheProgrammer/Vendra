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
        // Which version of each index's settings (config/search.php) was
        // applied to the engine: the search counterpart of the migrations
        // table, read and written by search:configure.
        Schema::create('search_index_versions', function (Blueprint $table): void {
            // The engine's name for the index, prefix included, so
            // environments sharing a database never mix their records.
            $table->string('index_name', 100)->primary();
            $table->unsignedInteger('version');
            $table->char('settings_hash', 64);
            $table->timestampTz('applied_at', 6);
        });

        TenantRls::markPlatformTable('search_index_versions', 'index settings are the same for every tenant');
    }

    public function down(): void
    {
        Schema::dropIfExists('search_index_versions');
    }
};
