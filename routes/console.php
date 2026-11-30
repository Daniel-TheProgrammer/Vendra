<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schedule;

/*
|--------------------------------------------------------------------------
| Scheduled tasks
|--------------------------------------------------------------------------
|
| Run by the "scheduler" container (php artisan schedule:work). Every task is
| idempotent and guarded against overlapping runs and multiple servers.
|
*/

// The levels the dashboards and alerts read (docs/observability.md).
Schedule::command('ops:snapshot')
    ->everyMinute()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('idempotency:prune')
    ->dailyAt('03:15')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('ledger:reconcile')
    ->dailyAt('02:30')
    ->withoutOverlapping()
    ->onOneServer();

// After ledger:reconcile, so a payments discrepancy is never a ledger drift.
Schedule::command('payments:reconcile')
    ->dailyAt('02:45')
    ->withoutOverlapping()
    ->onOneServer();

// After ledger:reconcile: the read models are rebuilt from a checked ledger.
Schedule::command('reports:rebuild')
    ->dailyAt('02:40')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('reports:prune-exports')
    ->dailyAt('03:50')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('outbox:prune')
    ->dailyAt('03:30')
    ->withoutOverlapping()
    ->onOneServer();

// Retries and lost first attempts of webhook deliveries.
Schedule::command('webhooks:deliver-due')
    ->everyMinute()
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('webhooks:prune')
    ->dailyAt('03:45')
    ->withoutOverlapping()
    ->onOneServer();

// Safety net for search documents whose sync failed for good (ADR 0011).
Schedule::command('search:rebuild')
    ->dailyAt('04:00')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('api-keys:notify-expiring')
    ->dailyAt('08:00')
    ->withoutOverlapping()
    ->onOneServer();
