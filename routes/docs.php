<?php

declare(strict_types=1);

use App\Http\Controllers\ApiDocsController;
use App\Http\Middleware\AuthorizeApiDocs;
use App\Shared\Infrastructure\Http\Middleware\ThrottleAnonymousClients;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API documentation
|--------------------------------------------------------------------------
|
| The committed OpenAPI document and a page rendering it. Outside the "api"
| group: no tenant, no JSON negotiation. AuthorizeApiDocs decides who may
| read them (config api.docs).
|
*/

Route::middleware([ThrottleAnonymousClients::class, AuthorizeApiDocs::class])->group(function (): void {
    Route::get('docs', [ApiDocsController::class, 'page'])->name('docs');
    Route::get('docs/openapi.yaml', [ApiDocsController::class, 'document'])->name('docs.document');
});
