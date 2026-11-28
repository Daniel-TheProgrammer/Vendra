<?php

declare(strict_types=1);

use App\Modules\Reporting\Http\Controllers\ExportController;
use App\Modules\Reporting\Http\Controllers\ReportController;
use Illuminate\Support\Facades\Route;

/*
 * reports.view: every role (staff and read-only included); the
 * reports:read scope for API keys.
 */
Route::middleware(['auth:sanctum,api-key', 'tenant', 'permission:reports.view'])->prefix('reports')->name('reports.')->group(function (): void {
    Route::get('sales', [ReportController::class, 'sales'])->name('sales');
    Route::get('top-products', [ReportController::class, 'topProducts'])->name('top-products');
    Route::get('ledger-summary', [ReportController::class, 'ledgerSummary'])->name('ledger-summary');

    Route::get('exports/{export}', [ExportController::class, 'show'])->whereUuid('export')->name('exports.show');
    Route::post('exports', [ExportController::class, 'store'])->middleware('idempotent')->name('exports.store');
});
