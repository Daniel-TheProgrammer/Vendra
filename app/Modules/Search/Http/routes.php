<?php

declare(strict_types=1);

use App\Modules\Search\Http\Controllers\SearchController;
use Illuminate\Support\Facades\Route;

/*
 * Searching needs the same permission as listing what is searched:
 * catalog.view for products, orders.view for orders.
 */
Route::middleware(['auth:sanctum,api-key', 'tenant'])->prefix('search')->name('search.')->group(function (): void {
    Route::get('products', [SearchController::class, 'products'])->middleware('permission:catalog.view')->name('products');
    Route::get('orders', [SearchController::class, 'orders'])->middleware('permission:orders.view')->name('orders');
});
