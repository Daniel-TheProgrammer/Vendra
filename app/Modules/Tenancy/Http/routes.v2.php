<?php

declare(strict_types=1);

use App\Modules\Tenancy\Http\Controllers\V2\ShowCurrentTenantController;
use Illuminate\Support\Facades\Route;

/*
 * What v2 changes in this module (ADR 0013). Everything else is inherited
 * from routes.php.
 */
Route::middleware(['auth:sanctum,api-key', 'tenant'])->group(function (): void {
    // "plan" is an object with the plan's limits instead of its code.
    Route::get('tenant', ShowCurrentTenantController::class)->middleware('permission:tenant.view')->name('tenant.show');
});
