<?php

declare(strict_types=1);

use App\Modules\Tenancy\Http\Controllers\ShowCurrentTenantController;
use App\Modules\Tenancy\Http\Controllers\ShowFeaturesController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum,api-key', 'tenant'])->group(function (): void {
    Route::get('tenant', ShowCurrentTenantController::class)->middleware('permission:tenant.view')->name('tenant.show');
    // No permission: every member's client needs to know what the tenant has.
    Route::get('me/features', ShowFeaturesController::class)->name('me.features');
});
