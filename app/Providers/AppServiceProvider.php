<?php

declare(strict_types=1);

namespace App\Providers;

use Illuminate\Contracts\Validation\UncompromisedVerifier;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\NotPwnedVerifier;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // The breach check on new passwords waits 30 s by default; a slow
        // third party must not hold a registration for that long.
        $this->app->singleton(UncompromisedVerifier::class, static fn ($app): NotPwnedVerifier => new NotPwnedVerifier($app->make(HttpFactory::class), 5));
    }

    public function boot(): void
    {
        // A floor for every outbound call made with the HTTP client: without
        // it Guzzle waits forever. Clients that know better set their own
        // (Stripe, webhook deliveries, Meilisearch).
        Http::globalOptions(['connect_timeout' => 5, 'timeout' => 30]);

        // Lazy loading, silently discarded attributes and missing-attribute
        // access are bugs; surface them everywhere except production.
        Model::shouldBeStrict(! $this->app->isProduction());

        // migrate:fresh and friends must never run against production data.
        DB::prohibitDestructiveCommands($this->app->isProduction());
    }
}
