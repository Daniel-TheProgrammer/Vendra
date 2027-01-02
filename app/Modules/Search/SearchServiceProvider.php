<?php

declare(strict_types=1);

namespace App\Modules\Search;

use App\Modules\Catalog\Domain\Events\PriceChanged;
use App\Modules\Catalog\Domain\Events\ProductArchived;
use App\Modules\Catalog\Domain\Events\ProductCreated;
use App\Modules\Catalog\Domain\Events\ProductUpdated;
use App\Modules\Orders\Domain\Events\OrderCancelled;
use App\Modules\Orders\Domain\Events\OrderFulfilled;
use App\Modules\Orders\Domain\Events\OrderPaid;
use App\Modules\Orders\Domain\Events\OrderPaymentRequested;
use App\Modules\Orders\Domain\Events\OrderPlaced;
use App\Modules\Orders\Domain\Events\OrderRefunded;
use App\Modules\Search\Application\Engine\SearchEngine;
use App\Modules\Search\Console\ConfigureIndexesCommand;
use App\Modules\Search\Console\RebuildIndexCommand;
use App\Modules\Search\Infrastructure\Listeners\IndexChangedEntities;
use App\Modules\Search\Infrastructure\Meilisearch\MeilisearchCheck;
use App\Modules\Search\Infrastructure\Meilisearch\MeilisearchEngine;
use App\Modules\Search\Infrastructure\Meilisearch\TenantTokens;
use App\Modules\Search\Infrastructure\Memory\InMemorySearchEngine;
use App\Shared\Application\Clock\Clock;
use App\Shared\Infrastructure\Health\HealthCheck;
use App\Shared\Infrastructure\Module\ModuleServiceProvider;
use GuzzleHttp\Client as GuzzleClient;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Event;
use InvalidArgumentException;
use Meilisearch\Client;

final class SearchServiceProvider extends ModuleServiceProvider
{
    /**
     * The HTTP client Meilisearch is reached with, bounded by a timeout so a
     * slow engine fails a search instead of holding the request.
     */
    public const HTTP_CLIENT = 'search.meilisearch.http';

    protected function moduleName(): string
    {
        return 'Search';
    }

    protected function moduleCommands(): array
    {
        return [ConfigureIndexesCommand::class, RebuildIndexCommand::class];
    }

    public function register(): void
    {
        $this->app->singleton(SearchEngine::class, static function (Application $app): SearchEngine {
            $config = $app->make(Config::class);

            return match ($config->string('search.engine')) {
                'meilisearch' => $app->make(MeilisearchEngine::class),
                'memory' => $app->make(InMemorySearchEngine::class),
                default => throw new InvalidArgumentException('search.engine must be "meilisearch" or "memory".'),
            };
        });

        $this->app->singleton(InMemorySearchEngine::class);

        if ($this->app->make(Config::class)->get('search.engine') === 'meilisearch') {
            $this->app->tag(MeilisearchCheck::class, HealthCheck::TAG);
        }

        $this->app->singleton(self::HTTP_CLIENT, static function (Application $app): GuzzleClient {
            $timeout = $app->make(Config::class)->integer('search.meilisearch.timeout_seconds', 5);

            return new GuzzleClient(['timeout' => $timeout, 'connect_timeout' => min(2, $timeout)]);
        });

        // The admin client: indexing and configuration only, never searches.
        $this->app->singleton(Client::class, static function (Application $app): Client {
            $config = $app->make(Config::class);

            return new Client($config->string('search.meilisearch.host'), (string) $config->get('search.meilisearch.key'), $app->make(self::HTTP_CLIENT));
        });

        $this->app->singleton(TenantTokens::class, static function (Application $app): TenantTokens {
            $config = $app->make(Config::class);
            $prefix = $config->string('search.prefix');

            return new TenantTokens(
                admin: $app->make(Client::class),
                cache: $app->make(Cache::class),
                clock: $app->make(Clock::class),
                searchKeyUid: $config->string('search.meilisearch.search_key_uid'),
                prefix: $prefix,
                indexes: array_map(static fn (int|string $index): string => $prefix.$index, array_keys($config->array('search.indexes'))),
                ttlSeconds: $config->integer('search.meilisearch.token_ttl_seconds', 600),
            );
        });

        $this->app->singleton(MeilisearchEngine::class, static function (Application $app): MeilisearchEngine {
            $config = $app->make(Config::class);

            return new MeilisearchEngine(
                admin: $app->make(Client::class),
                tokens: $app->make(TenantTokens::class),
                http: $app->make(self::HTTP_CLIENT),
                host: $config->string('search.meilisearch.host'),
                prefix: $config->string('search.prefix'),
            );
        });
    }

    public function boot(): void
    {
        parent::boot();

        Event::listen([
            ProductCreated::class,
            ProductUpdated::class,
            ProductArchived::class,
            PriceChanged::class,
            OrderPlaced::class,
            OrderPaymentRequested::class,
            OrderPaid::class,
            OrderFulfilled::class,
            OrderCancelled::class,
            OrderRefunded::class,
        ], IndexChangedEntities::class);
    }
}
