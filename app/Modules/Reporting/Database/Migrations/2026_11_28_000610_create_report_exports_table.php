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
        // A CSV export requested through the API, built by a queued job into
        // object storage (S3; MinIO locally) and downloaded by signed URL.
        Schema::create('report_exports', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->tenantId();
            $table->string('report', 30);
            $table->jsonb('parameters');
            $table->string('status', 12);
            // The user or API key that asked; a user is e-mailed the link.
            $table->uuid('requested_by')->nullable();
            $table->string('path', 300)->nullable();
            $table->unsignedInteger('row_count')->nullable();
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->string('error', 500)->nullable();
            $table->timestampTz('created_at', 6);
            $table->timestampTz('completed_at', 6)->nullable();
            // When the file is deleted; the row stays, marked expired.
            $table->timestampTz('expires_at', 6)->nullable();

            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'created_at']);
        });

        DB::statement("ALTER TABLE report_exports ADD CONSTRAINT report_exports_status_check CHECK (status IN ('pending', 'ready', 'failed', 'expired'))");
        DB::statement("ALTER TABLE report_exports ADD CONSTRAINT report_exports_ready_check CHECK (status <> 'ready' OR (path IS NOT NULL AND completed_at IS NOT NULL))");
        DB::statement("CREATE INDEX report_exports_expiring ON report_exports (expires_at) WHERE status = 'ready'");

        TenantRls::enable('report_exports');
    }

    public function down(): void
    {
        Schema::dropIfExists('report_exports');
    }
};
