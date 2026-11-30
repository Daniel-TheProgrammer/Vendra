<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;

/**
 * Never run: HealthCheckTest adds this directory to the migrator's paths to
 * make a migration pending.
 */
return new class extends Migration
{
    public function up(): void {}
};
