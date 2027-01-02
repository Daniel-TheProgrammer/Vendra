<?php

declare(strict_types=1);

namespace App\Modules\Search\Application\Indexing;

use App\Modules\Search\Application\Engine\SearchEngine;
use App\Modules\Search\Domain\IndexSettingsDrift;
use App\Modules\Search\Domain\SearchUnavailable;
use App\Shared\Application\Clock\Clock;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\ConnectionInterface;

/**
 * Applies index settings the way migrations apply schema changes: each index
 * declares a version, the version applied is recorded, and only a newer one
 * is applied. Changing the settings without bumping the version, or running
 * older code against a newer index, is refused rather than guessed at.
 */
final readonly class ConfigureIndexes
{
    private const TABLE = 'search_index_versions';

    public function __construct(
        private Indexers $indexers,
        private SearchEngine $engine,
        private ConnectionInterface $db,
        private Clock $clock,
        private Config $config,
    ) {}

    /**
     * @param  bool  $force  apply even an applied version, e.g. to a new, empty engine
     * @return array<string, string> per index: "applied vN" or "up to date (vN)"
     *
     * @throws IndexSettingsDrift
     * @throws SearchUnavailable
     */
    public function __invoke(bool $force = false): array
    {
        $outcomes = [];

        foreach ($this->definitions() as $definition) {
            $outcomes[$definition->index] = $this->configure($definition, $force);
        }

        return $outcomes;
    }

    /**
     * @return list<IndexDefinition>
     */
    public function definitions(): array
    {
        return array_map(function (string $index): IndexDefinition {
            $config = $this->config->get('search.indexes.'.$index);

            return IndexDefinition::fromConfig($index, is_array($config) ? $config : []);
        }, $this->indexers->names());
    }

    private function configure(IndexDefinition $definition, bool $force): string
    {
        $name = $this->config->string('search.prefix').$definition->index;
        $applied = $this->db->table(self::TABLE)->where('index_name', $name)->first(['version', 'settings_hash']);

        if ($applied !== null && ! $force) {
            $version = (int) $applied->version;

            if ($version > $definition->version) {
                throw IndexSettingsDrift::ahead($definition->index, $version, $definition->version);
            }

            if ($version === $definition->version) {
                if (! hash_equals((string) $applied->settings_hash, $definition->hash())) {
                    throw IndexSettingsDrift::changedWithoutVersion($definition->index, $version);
                }

                return sprintf('up to date (v%d)', $version);
            }
        }

        $this->engine->configure($definition->index, $definition->settings);

        $this->db->table(self::TABLE)->upsert([[
            'index_name' => $name,
            'version' => $definition->version,
            'settings_hash' => $definition->hash(),
            'applied_at' => $this->clock->now()->utc()->format('Y-m-d H:i:s.uP'),
        ]], ['index_name'], ['version', 'settings_hash', 'applied_at']);

        return sprintf('applied v%d', $definition->version);
    }
}
