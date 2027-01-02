<?php

declare(strict_types=1);

use App\Http\Controllers\HealthController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Readiness
|--------------------------------------------------------------------------
|
| GET /health: is every dependency usable (docs/observability.md)? For
| Docker's health check and the deploy script. Outside the "api" group and
| not throttled: its callers are probes on a timer, without credentials.
| Liveness is the framework's GET /up (bootstrap/app.php).
|
*/

Route::get('health', HealthController::class)->name('health');
