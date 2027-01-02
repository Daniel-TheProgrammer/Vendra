<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Module;

use App\Shared\Domain\Event\DomainEvent;
use App\Shared\Infrastructure\Http\Versioning\ApiVersion;
use App\Shared\Infrastructure\Outbox\EventRegistry;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * Wires one module under app/Modules/<Name> into the framework.
 *
 * By convention a module may provide:
 *   Database/Migrations/   loaded automatically
 *   Http/routes.php        served under every API version (config api.versions)
 *   Http/routes.<v>.php    what version <v> changes: routes it redeclares replace
 *                          the inherited ones (ADR 0013)
 *   moduleCommands()       Artisan commands to register
 *   moduleEvents()         domain events, for the outbox relay to rebuild
 *   modulePolicies()       model => policy map
 */
abstract class ModuleServiceProvider extends ServiceProvider
{
    abstract protected function moduleName(): string;

    public function boot(): void
    {
        $base = app_path('Modules/'.$this->moduleName());

        if (is_dir($base.'/Database/Migrations')) {
            $this->loadMigrationsFrom($base.'/Database/Migrations');
        }

        if (is_file($base.'/Http/routes.php')) {
            $this->registerRoutes($base.'/Http');
        }

        $this->app->make(EventRegistry::class)->register(...$this->moduleEvents());

        foreach ($this->modulePolicies() as $model => $policy) {
            Gate::policy($model, $policy);
        }

        if ($this->app->runningInConsole()) {
            $this->commands($this->moduleCommands());
        }
    }

    /**
     * Every version inherits the base routes; a version's own file comes
     * after them, so a route it declares again (same method and URI) replaces
     * the inherited one, name included.
     */
    private function registerRoutes(string $directory): void
    {
        foreach (array_filter(config()->array('api.versions', ['v1']), is_string(...)) as $version) {
            $group = Route::middleware(['api', ApiVersion::class.':'.$version])
                ->prefix('api/'.$version)
                ->name('api.'.$version.'.');

            $group->group($directory.'/routes.php');

            if (is_file($directory.'/routes.'.$version.'.php')) {
                $group->group($directory.'/routes.'.$version.'.php');
            }
        }
    }

    /**
     * @return list<class-string>
     */
    protected function moduleCommands(): array
    {
        return [];
    }

    /**
     * The domain events this module raises, so the outbox relay can rebuild
     * them (ADR 0010).
     *
     * @return list<class-string<DomainEvent>>
     */
    protected function moduleEvents(): array
    {
        return [];
    }

    /**
     * @return array<class-string, class-string>
     */
    protected function modulePolicies(): array
    {
        return [];
    }
}
