<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('outbox_messages', function (Blueprint $table): void {
            // What caused the event (request id, principal, W3C trace context),
            // resumed by the relay so its listeners log and trace as part of
            // the request that recorded it (docs/observability.md). Not part
            // of the event: never published, never shown to tenants.
            $table->jsonb('context')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('outbox_messages', function (Blueprint $table): void {
            $table->dropColumn('context');
        });
    }
};
